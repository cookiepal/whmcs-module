<?php

declare(strict_types=1);

namespace WHMCS\Module\Server\CookiePal;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * What each cookiepal_<Function> in cookiepal.php does. Those functions only call in here,
 * so that WHMCS sees no helper function it could mistake for a module command.
 *
 * Errors come back the way WHMCS expects: a string other than 'success' for the account
 * actions, `['success' => false, ...]` for TestConnection and single sign-on.
 */
final class Module
{
    public const VERSION = '1.0.0';
    public const SUPPORT_EMAIL = 'support@cookiepal.io';

    /** The API's 401 message for a website this agency doesn't hold. Other 401s have other messages. */
    private const NOT_LINKED_TO_AGENCY = 'This website is not linked to your agency.';

    /**
     * The API's 401 message for a customer that doesn't list this agency: the agency was unlinked from all of the
     * customer's websites, or the key is another agency's.
     */
    private const CUSTOMER_NOT_LINKED = 'Customer does not belong to this agency';

    /** What a website or customer that isn't this agency's any more means for Create (see notHeldMessage). */
    private const CREATE_CANT_FINISH = 'so Create can\'t finish';

    /** The SSO route's codeless 400 for a website not on the customer, from before its 404 DOMAIN_NOT_FOUND. */
    private const WEBSITE_NOT_ON_CUSTOMER = 'Domain does not belong to the specified customer';

    /** CookiePal deletes a removed customer or website a day later; this allows for the deletion running late. */
    private const REMOVAL_WINDOW_SECONDS = 2 * 86400;

    private const PLAN_CONFLICTS = [
        'SCHEDULED_FOR_DELETION' => 'This CookiePal website is scheduled for deletion, so its plan can\'t change.',
        'PLAN_NOT_MANAGED_BY_AGENCY' => 'The customer pays for this website\'s plan in CookiePal themselves, '
            . 'so WHMCS can\'t change it.',
        'FREE_PLAN_OVER_LIMIT' => 'This website has more traffic than the free plan allows. Choose a paid plan.',
        'PLAN_CHANGE_CONFLICT' => 'Another plan change for this website was in progress. Try again in a minute.',
    ];

    private static ?Transport $transport = null;

    /** @internal Tests only: the transport every API client uses. Null restores curl. */
    public static function useTransport(?Transport $transport): void
    {
        self::$transport = $transport;
    }

    /** @param array<string, mixed> $params */
    public static function createAccount(array $params): string
    {
        return self::run('CreateAccount', $params, function () use ($params): string {
            $serviceId = self::serviceId($params);
            $clientId = self::intParam($params, 'userid');
            $store = new ServiceStore();

            // WHMCS admins retry. A service that already has its website is done.
            $existing = $store->find($serviceId);
            if ($existing !== null && !$existing->isTerminated()) {
                return 'success';
            }

            $domain = Hostname::website(self::stringParam($params, 'domain'));
            $plan = Plan::fromParams($params);
            $api = self::api($params, 'CreateAccount');
            // Run again after a lost answer, either create answers 200 with the website its first call made, which
            // is moved to this Create's plan if the product's plan changed in between, then saved like a 201.
            $key = IdempotencyKey::forCreate($serviceId, $existing);

            // A second order from the same client, on the same CookiePal server, adds a website to its customer.
            $serverId = self::intParam($params, 'serverid');
            $live = $clientId > 0 ? $store->findLiveForClient($clientId, $serverId, $serviceId) : null;
            if ($live === null && $clientId > 0) {
                $live = self::ownedOnOtherServer($api, $store, $clientId, $serverId);
            }
            if ($live !== null) {
                $domainId = self::addDomainToCustomer(
                    $api,
                    $store,
                    $live->customerId,
                    $domain,
                    $plan,
                    $serviceId,
                    $clientId,
                    $serverId,
                    $key
                );
                if ($domainId !== null) {
                    self::saveCreated($store, $serviceId, $serverId, $clientId, $live->customerId, $domainId);

                    return 'success';
                }
                // That customer is gone from CookiePal: start a new one below.
            }

            [$customerId, $domainId] = self::createCustomer(
                $api,
                $store,
                $params,
                $serviceId,
                $serverId,
                $clientId,
                $domain,
                $plan,
                $key
            );
            self::saveCreated($store, $serviceId, $serverId, $clientId, $customerId, $domainId);

            return 'success';
        });
    }

    /** @param array<string, mixed> $params */
    public static function suspendAccount(array $params): string
    {
        return self::run('SuspendAccount', $params, function () use ($params): string {
            $record = self::liveRecord($params);
            try {
                self::api($params, 'SuspendAccount')->suspend($record->customerId, $record->domainId);
            } catch (ApiException $e) {
                if ($e->is(409, 'SCHEDULED_FOR_DELETION')) {
                    throw new ModuleException(
                        'This CookiePal website is scheduled for deletion, so it can\'t be suspended.'
                    );
                }
                $notHeld = self::notHeldMessage(
                    $e,
                    $record->customerId,
                    $record->domainId,
                    'so it can\'t be suspended'
                );
                if ($notHeld !== null) {
                    throw new ModuleException($notHeld);
                }
                throw $e;
            }

            return 'success';
        });
    }

    /** @param array<string, mixed> $params */
    public static function unsuspendAccount(array $params): string
    {
        return self::run('UnsuspendAccount', $params, function () use ($params): string {
            $record = self::liveRecord($params);
            try {
                self::api($params, 'UnsuspendAccount')->unsuspend($record->customerId, $record->domainId);
            } catch (ApiException $e) {
                if ($e->is(409, 'SCHEDULED_FOR_DELETION')) {
                    throw new ModuleException(
                        'This CookiePal website is scheduled for deletion, so it can\'t be unsuspended.'
                    );
                }
                $notHeld = self::notHeldMessage(
                    $e,
                    $record->customerId,
                    $record->domainId,
                    'so it can\'t be unsuspended'
                );
                if ($notHeld !== null) {
                    throw new ModuleException($notHeld);
                }
                throw $e;
            }

            return 'success';
        });
    }

    /** @param array<string, mixed> $params */
    public static function changePackage(array $params): string
    {
        return self::run('ChangePackage', $params, function () use ($params): string {
            $record = self::liveRecord($params);
            $plan = Plan::fromParams($params);
            self::setPlan(
                self::api($params, 'ChangePackage'),
                $record->customerId,
                $record->domainId,
                $plan,
                'so its plan can\'t change'
            );

            return 'success';
        });
    }

    /**
     * Removes the service's website, or its whole CookiePal customer when nothing else uses it.
     * The customer is never deleted while another live service of this WHMCS points at it, and CookiePal
     * refuses to delete one that has websites this agency doesn't manage: then only the website is deleted, or
     * suspended when CookiePal won't delete it either.
     *
     * @param array<string, mixed> $params
     */
    public static function terminateAccount(array $params): string
    {
        return self::run('TerminateAccount', $params, function () use ($params): string {
            $serviceId = self::serviceId($params);
            $store = new ServiceStore();
            $record = $store->find($serviceId);
            if ($record === null || $record->isTerminated()) {
                return 'success';
            }

            $api = self::api($params, 'TerminateAccount');
            // The Activity Log line saying why CookiePal kept something, written once the service has ended.
            $line = null;
            try {
                $customer = $api->getCustomer($record->customerId);
            } catch (ApiException $e) {
                $unlinked = self::isUnlinked($e, self::CUSTOMER_NOT_LINKED);
                if (!$e->is(404) && !$unlinked) {
                    throw $e;
                }
                if ($unlinked) {
                    // Unlinking the agency from all the customer's websites unlinks the customer too. Another
                    // agency's key gets the same answer, and once the service ends Terminate won't call CookiePal
                    // again, so the line gives the way back.
                    $line = 'service #' . $serviceId . ' is terminated without deleting anything in CookiePal: '
                        . 'customer ' . $record->customerId . ' is no longer linked to your agency. If this server\'s '
                        . 'API key is another agency\'s, put your agency\'s key back and contact CookiePal support ('
                        . self::SUPPORT_EMAIL . ') with the service ID to remove its website ' . $record->domainId
                        . ': running Terminate again won\'t call CookiePal.';
                }

                return self::endService($store, $serviceId, $line);
            }

            $own = self::findDomain($customer, $record->domainId);
            // Other websites that keep the customer: active ones, not inactive or scheduled ones.
            $otherActive = array_filter(
                self::domainsOf($customer),
                fn (array $d): bool => $d !== $own && self::isUsable($d)
            );
            $sharedWith = $store->findOtherLiveOnCustomer($record->customerId, $serviceId);

            if ($sharedWith === null && $otherActive === []) {
                try {
                    self::ignoreNotFound(fn () => $api->deleteCustomer($record->customerId));
                } catch (ApiException $e) {
                    if (self::isUnlinked($e, self::CUSTOMER_NOT_LINKED)) {
                        // The customer moved away from this agency between the GET and the delete.
                        $line = 'service #' . $serviceId . ' is terminated, but CookiePal didn\'t delete customer '
                            . $record->customerId . ', because it\'s no longer linked to your agency.';
                    } elseif (!$e->is(409, 'CUSTOMER_HAS_OTHER_WEBSITES')) {
                        throw $e;
                    } elseif ($own === null) {
                        // The customer also has websites this agency doesn't manage, which the GET doesn't list and
                        // which keep the customer. Only the service's own website would go, and it's no longer among
                        // this agency's websites either (deleted or unlinked).
                        $line = self::notListedLine($serviceId, $record) . ', and that customer has websites your '
                            . 'agency doesn\'t manage.';
                    } elseif (!self::isBeingRemoved($own)) {
                        $line = self::deleteWebsite($api, $serviceId, $record, $own, null, true);
                    }
                }
            } elseif ($own === null) {
                $line = self::notListedLine($serviceId, $record) . '.';
            } elseif (!self::isBeingRemoved($own)) {
                $line = self::deleteWebsite($api, $serviceId, $record, $own, $sharedWith, false);
            }

            return self::endService($store, $serviceId, $line);
        });
    }

    /** Marks the service terminated, then writes the Activity Log line, if any: a failed mark leaves no line. */
    private static function endService(ServiceStore $store, int $serviceId, ?string $line): string
    {
        $store->markTerminated($serviceId);
        if ($line !== null) {
            Logger::activity($line);
        }

        return 'success';
    }

    /**
     * DELETE /external/domain for the service's website. Returns when the service can end: the website is
     * deleted, already gone, or kept by CookiePal.
     *
     * @param array<mixed> $own the website's item from the customer GET
     * @param bool $customerHasOtherWebsites the customer delete was refused because the customer has websites
     *     this agency doesn't manage
     *
     * @return string|null the Activity Log line saying why CookiePal kept the website, or null when it is going
     */
    private static function deleteWebsite(
        ApiClient $api,
        int $serviceId,
        ServiceRecord $record,
        array $own,
        ?ServiceRecord $sharedWith,
        bool $customerHasOtherWebsites
    ): ?string {
        try {
            self::ignoreNotFound(fn () => $api->deleteDomain($record->customerId, $record->domainId));
        } catch (ApiException $e) {
            $kept = 'service #' . $serviceId . ' is terminated, but CookiePal didn\'t delete its ';
            $website = 'website ' . $record->domainId . ' on customer ' . $record->customerId;
            $notLinked = ', because it\'s no longer linked to your agency.';
            if (self::isWebsiteUnlinked($e)) {
                // The website, or its customer, moved away from this agency between the GET and the delete. Any
                // other 401 (no key) still fails.
                return $kept . $website . $notLinked;
            }
            if (!self::isUsable($own) && $e->is(400)) {
                // An inactive website the API won't delete: its "only active domain" check can count against
                // it when exactly one other website is active. The service ends; the website stays inactive.
                // Any 400 counts, since the route's other 400 has no code to tell them apart.
                return $kept . 'inactive ' . $website . ': ' . $e->adminMessage();
            }
            if ($customerHasOtherWebsites && $e->is(400, 'ONLY_ACTIVE_DOMAIN')) {
                // The customer's other websites are all inactive, and some aren't this agency's. Neither delete is
                // allowed, so the website is suspended: its banner goes off and the agency stops paying for it, as
                // after a delete. One the customer pays for themselves can't be suspended, and costs the agency
                // nothing.
                $onlyActive = $kept . $website . ', because it\'s the customer\'s only active website and the '
                    . 'customer has websites your agency doesn\'t manage.';
                $stays = ' The website stays in CookiePal, ';
                $next = '. Contact CookiePal support (' . self::SUPPORT_EMAIL . ') if it should go.';
                try {
                    $api->suspend($record->customerId, $record->domainId);

                    return $onlyActive . $stays . 'suspended' . $next;
                } catch (ApiException $suspendError) {
                    // Scheduled for deletion, or gone, since the delete: it is going, as after a delete.
                    if ($suspendError->is(409, 'SCHEDULED_FOR_DELETION')
                        || ($suspendError->is(404) && !$suspendError->is(404, 'DOMAIN_NOT_FOUND'))) {
                        return null;
                    }
                    // No longer this agency's since the delete: CookiePal answers 404 DOMAIN_NOT_FOUND, or 401 on
                    // an older API.
                    if ($suspendError->is(404, 'DOMAIN_NOT_FOUND')) {
                        return $onlyActive . ' CookiePal didn\'t suspend it either: it\'s no longer on the customer, '
                            . 'or no longer linked to your agency.';
                    }
                    if (self::isWebsiteUnlinked($suspendError)) {
                        return $onlyActive . ' CookiePal didn\'t suspend it either' . $notLinked;
                    }
                    if ($suspendError->is(409, 'PLAN_NOT_MANAGED_BY_AGENCY')) {
                        return $onlyActive . $stays . 'on the plan the customer pays for' . $next;
                    }
                    throw $suspendError;
                }
            }
            if ($sharedWith === null || !$e->is(400, 'ONLY_ACTIVE_DOMAIN')) {
                throw $e;
            }
            // The other service's website isn't active in CookiePal, so this is the customer's
            // only active one. Terminating that service first lets this one remove the customer, or, when the
            // customer has websites this agency doesn't manage, delete or suspend this website.
            throw new ModuleException(
                'CookiePal won\'t remove ' . $record->domainId . ' because it\'s the customer\'s only '
                . 'active website, and service #' . $sharedWith->serviceId . ' still uses that customer. '
                . 'Terminate service #' . $sharedWith->serviceId . ' first, then run Terminate again, '
                . 'or contact CookiePal support (' . self::SUPPORT_EMAIL . ').'
            );
        }

        return null;
    }

    /** A 401 with one of the API's "not linked to your agency" messages, which carry no code. */
    private static function isUnlinked(ApiException $e, string $message): bool
    {
        return $e->is(401) && $e->hasMessage($message);
    }

    /** A website route's 401 for a website, or a customer, no longer linked to this agency. */
    private static function isWebsiteUnlinked(ApiException $e): bool
    {
        return self::isUnlinked($e, self::NOT_LINKED_TO_AGENCY) || self::isUnlinked($e, self::CUSTOMER_NOT_LINKED);
    }

    /**
     * The plan, suspension, scan and SSO routes' answer for a website not on the customer or not this agency's:
     * 404 DOMAIN_NOT_FOUND, or the 401 "not linked" from an API that answered that instead.
     */
    private static function isWebsiteNotHeld(ApiException $e): bool
    {
        return $e->is(404, 'DOMAIN_NOT_FOUND') || self::isUnlinked($e, self::NOT_LINKED_TO_AGENCY);
    }

    /**
     * The admin's message when a website route answers that the website, or its customer, isn't this agency's any
     * more; null for any other answer. $outcome says what that means for the action. Refresh status explains both
     * cases, so that is the next step, except for Create, whose service has nothing to refresh yet.
     */
    private static function notHeldMessage(
        ApiException $e,
        string $customerId,
        string $domainId,
        string $outcome
    ): ?string {
        $next = $outcome === self::CREATE_CANT_FINISH
            ? 'Contact CookiePal support (' . self::SUPPORT_EMAIL . ') with the service ID.'
            : 'Click Refresh status for what to do.';
        if (self::isWebsiteNotHeld($e)) {
            return 'The website ' . $domainId . ' is no longer on this CookiePal customer, or no longer linked to '
                . 'your agency, ' . $outcome . '. ' . $next;
        }
        if (self::isUnlinked($e, self::CUSTOMER_NOT_LINKED)) {
            return 'CookiePal customer ' . $customerId . ' isn\'t linked to this server\'s agency, ' . $outcome . '. '
                . $next;
        }

        return null;
    }

    /** The start of the Activity Log line for a service whose website the customer GET no longer lists. */
    private static function notListedLine(int $serviceId, ServiceRecord $record): string
    {
        return 'service #' . $serviceId . ' is terminated without deleting anything in CookiePal: its website '
            . $record->domainId . ' is no longer among your agency\'s websites on customer ' . $record->customerId;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{success: bool, error: string}
     */
    public static function testConnection(array $params): array
    {
        try {
            self::api($params, 'TestConnection')->listCustomers();

            return ['success' => true, 'error' => ''];
        } catch (ApiException $e) {
            return ['success' => false, 'error' => $e->adminMessage()];
        } catch (\Throwable $e) {
            Logger::unexpected('TestConnection', $params, $e);

            return ['success' => false, 'error' => 'CookiePal module error: ' . $e->getMessage()];
        }
    }

    /**
     * The client sees only client-safe text from the language file; the admin area gets the detail,
     * which is also in the Module Log.
     *
     * @param array<string, mixed> $params
     *
     * @return array{success: bool, redirectTo?: string, errorMsg?: string}
     */
    public static function serviceSingleSignOn(array $params): array
    {
        $admin = defined('ADMINAREA');
        try {
            $record = self::liveRecord($params);
            $result = self::api($params, 'ServiceSingleSignOn')->createSsoLink($record->customerId, $record->domainId);
            $url = $result['url'] ?? null;
            if (!is_string($url) || preg_match('#^https://#i', $url) !== 1) {
                throw new ApiException(200, 'CookiePal returned no sign-in link.', ApiException::BAD_RESPONSE);
            }

            return ['success' => true, 'redirectTo' => $url];
        } catch (ApiException $e) {
            if ($e->is(409, 'SSO_USER_NOT_ELIGIBLE')) {
                return ['success' => false, 'errorMsg' => $admin
                    ? 'The customer\'s CookiePal user can\'t sign in with a link, for example because their '
                        . 'account needs two-factor authentication. They can sign in at app.cookiepal.io with the '
                        . 'email the invite went to.'
                    : Lang::forParams($params)['sso_sign_in']];
            }
            $websiteGone = self::isWebsiteNotHeld($e)
                || ($e->is(400) && $e->hasMessage(self::WEBSITE_NOT_ON_CUSTOMER));
            if (!$admin && ($websiteGone || $e->is(404, 'CUSTOMER_NOT_FOUND'))) {
                // Gone from CookiePal, so trying again won't help: the client is told it's missing, as on the
                // overview.
                return ['success' => false, 'errorMsg' => Lang::forParams($params)['missing']];
            }
            if ($websiteGone) {
                return ['success' => false, 'errorMsg' => 'This website is no longer on the CookiePal customer, or no '
                    . 'longer linked to your agency. Click Refresh status for what to do.'];
            }
            $detail = $e->is(404, 'USER_NOT_FOUND')
                ? 'This CookiePal customer has no user to sign in as. Contact CookiePal support ('
                    . self::SUPPORT_EMAIL . ').'
                : $e->adminMessage();
        } catch (ModuleException $e) {
            $detail = $e->getMessage();
        } catch (\Throwable $e) {
            Logger::unexpected('ServiceSingleSignOn', $params, $e);
            $detail = 'CookiePal module error: ' . $e->getMessage();
        }

        return ['success' => false, 'errorMsg' => $admin ? $detail : Lang::forParams($params)['sso_unavailable']];
    }

    /**
     * The overview's module output: the install code, the plan, the banner status and the SSO button.
     *
     * @param array<string, mixed> $params
     *
     * @return array{tabOverviewModuleOutputTemplate: string, templateVariables: array<string, mixed>}
     */
    public static function clientArea(array $params): array
    {
        $serviceId = self::intParam($params, 'serviceid');
        $lang = Lang::forParams($params);
        $view = [
            'state' => 'pending',
            'domain' => '',
            'snippet' => '',
            'planLabel' => '',
            'installed' => false,
            'suspended' => false,
            'scheduledDeletion' => false,
        ];

        try {
            $record = $serviceId > 0 ? (new ServiceStore())->find($serviceId) : null;
            if ($record !== null && $record->isTerminated()) {
                $view['state'] = 'terminated';
            } elseif ($record !== null) {
                $view['domain'] = $record->domainId;
                $customer = self::api($params, 'ClientArea', true)->getCustomer($record->customerId);
                $domain = self::findDomain($customer, $record->domainId);
                $view['state'] = 'missing';
                if ($domain !== null) {
                    $facts = self::websiteFacts($domain);
                    $view = [
                        'state' => 'ready',
                        'domain' => $record->domainId,
                        'snippet' => Snippet::forHandler($facts['handler']),
                        'planLabel' => $facts['plan'] === Plan::OTHER
                            ? $lang['plan_other']
                            : Plan::LABELS[$facts['plan']],
                        'installed' => $facts['installed'],
                        'suspended' => $facts['suspended'],
                        'scheduledDeletion' => $facts['scheduledDeletion'] !== null,
                    ];
                }
            }
        } catch (\Throwable $e) {
            if (!$e instanceof ApiException) {
                Logger::unexpected('ClientArea', $params, $e);
            }
            // Waiting changes neither a 404 (the customer is gone) nor a 401 or 403 (the key doesn't own it, or was
            // refused): the client gets a notice to contact the host instead of "try again later".
            $view['state'] = match (true) {
                $e instanceof ApiException && $e->is(404) => 'missing',
                $e instanceof ApiException && ($e->is(401) || $e->is(403)) => 'unavailable',
                default => 'error',
            };
        }

        return [
            'tabOverviewModuleOutputTemplate' => 'templates/clientarea.tpl',
            'templateVariables' => [
                'cookiepal' => $view,
                'cookiepalLang' => $lang,
                'serviceid' => $serviceId,
            ],
        ];
    }

    /**
     * The fields on the service's page in the admin area. Values are HTML, so all are escaped.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, string>
     */
    public static function adminServicesTabFields(array $params): array
    {
        $serviceId = self::intParam($params, 'serviceid');
        try {
            $record = $serviceId > 0 ? (new ServiceStore())->find($serviceId) : null;
        } catch (\Throwable $e) {
            Logger::unexpected('AdminServicesTabFields', $params, $e);

            return ['CookiePal' => self::h('Couldn\'t read the module\'s table: ' . $e->getMessage())];
        }
        if ($record === null) {
            return ['CookiePal' => 'No CookiePal website yet. Run Create to set one up.'];
        }

        $fields = [
            'CookiePal customer ID' => self::h($record->customerId),
            'CookiePal website' => self::h($record->domainId),
        ];
        if ($record->isTerminated()) {
            return $fields + ['CookiePal status' => self::h('Terminated on ' . $record->terminatedAt . ' UTC')];
        }

        try {
            $customer = self::api($params, 'AdminServicesTabFields', true)->getCustomer($record->customerId);
        } catch (ApiException $e) {
            return $fields + ['CookiePal status' => self::h('Couldn\'t load: ' . $e->adminMessage())];
        } catch (\Throwable $e) {
            Logger::unexpected('AdminServicesTabFields', $params, $e);

            return $fields + [
                'CookiePal status' => self::h('Couldn\'t load: CookiePal module error: ' . $e->getMessage()),
            ];
        }
        $domain = self::findDomain($customer, $record->domainId);
        if ($domain === null) {
            return $fields + [
                'CookiePal status' => self::h(
                    'This website is no longer on the CookiePal customer, or no longer linked to your agency. Click '
                    . 'Refresh status for what to do.'
                ),
            ];
        }

        $facts = self::websiteFacts($domain);
        $status = $facts['active'] ? 'Active' : 'Inactive';
        if ($facts['scheduledDeletion'] !== null) {
            $status .= ', scheduled for deletion on ' . $facts['scheduledDeletion'];
        }
        $handler = $facts['handler'];

        return $fields + [
            'Plan' => $facts['plan'] === Plan::OTHER ? 'Other (set in CookiePal)' : Plan::LABELS[$facts['plan']],
            'Banner installed' => self::h(($facts['installed'] ? 'Yes' : 'No') . ' (' . $facts['verification'] . ')'),
            'Script URL' => Snippet::isSafeHandler($handler)
                ? '<a href="' . self::h($handler) . '" target="_blank" rel="noopener">' . self::h($handler) . '</a>'
                : self::h($handler),
            'Suspended' => $facts['suspended'] ? 'Yes' : 'No',
            'CookiePal status' => self::h($status),
        ];
    }

    /** @return array<string, string> */
    public static function adminCustomButtonArray(): array
    {
        return [
            'Start scan' => 'StartScan',
            'Refresh status' => 'RefreshStatus',
        ];
    }

    /** @param array<string, mixed> $params */
    public static function startScan(array $params): string
    {
        return self::run('StartScan', $params, function () use ($params): string {
            $record = self::liveRecord($params);
            try {
                self::api($params, 'StartScan')->startScan($record->customerId, $record->domainId);
            } catch (ApiException $e) {
                $notHeld = self::notHeldMessage($e, $record->customerId, $record->domainId, 'so it can\'t be scanned');
                if ($notHeld !== null) {
                    throw new ModuleException($notHeld);
                }
                throw $e;
            }

            return 'success';
        });
    }

    /**
     * Reads the website from CookiePal again. The admin tab shows the fresh status on reload.
     *
     * @param array<string, mixed> $params
     */
    public static function refreshStatus(array $params): string
    {
        return self::run('RefreshStatus', $params, function () use ($params): string {
            $record = self::liveRecord($params);
            // Linking again is the client's to do, in CookiePal; Terminate deletes only what is still linked.
            $relink = ' with your agency code ("Link to agency" in their CookiePal dashboard). Otherwise run Terminate '
                . 'to end the service; it deletes nothing that isn\'t linked to your agency.';
            try {
                $customer = self::api($params, 'RefreshStatus')->getCustomer($record->customerId);
            } catch (ApiException $e) {
                if (!self::isUnlinked($e, self::CUSTOMER_NOT_LINKED)) {
                    throw $e;
                }
                throw new ModuleException(
                    'CookiePal customer ' . $record->customerId . ' isn\'t linked to this server\'s agency. If the '
                    . 'server\'s API key is another agency\'s, put your agency\'s key in its Password field, then '
                    . 'click Refresh status again. If the client unlinked their websites, they can link '
                    . $record->domainId . ' again' . $relink
                );
            }
            if (self::findDomain($customer, $record->domainId) === null) {
                throw new ModuleException(
                    'The website ' . $record->domainId . ' is no longer on this CookiePal customer, or no longer '
                    . 'linked to your agency. If the client unlinked it, they can link it again' . $relink
                );
            }

            return 'success';
        });
    }

    /**
     * Runs one account action and turns every failure into the string WHMCS shows the admin.
     *
     * @param array<string, mixed> $params
     * @param callable(): string $body
     */
    private static function run(string $action, array $params, callable $body): string
    {
        try {
            return $body();
        } catch (ModuleException $e) {
            return $e->getMessage();
        } catch (ApiException $e) {
            return $e->adminMessage();
        } catch (\Throwable $e) {
            Logger::unexpected($action, $params, $e);

            return 'CookiePal module error: ' . $e->getMessage();
        }
    }

    /**
     * The API client for this call's server record.
     *
     * @param array<string, mixed> $params
     */
    private static function api(array $params, string $action, bool $forPage = false): ApiClient
    {
        return ApiClient::forServer(
            self::stringParam($params, 'serverhostname'),
            self::stringParam($params, 'serverpassword'),
            self::$transport ?? new CurlTransport(),
            $action,
            'CookiePal-WHMCS/' . self::VERSION,
            $forPage
        );
    }

    /** @param array<string, mixed> $params */
    private static function serviceId(array $params): int
    {
        $serviceId = self::intParam($params, 'serviceid');
        if ($serviceId <= 0) {
            throw new ModuleException('WHMCS passed no service ID.');
        }

        return $serviceId;
    }

    /** @param array<string, mixed> $params */
    private static function intParam(array $params, string $name): int
    {
        return is_numeric($params[$name] ?? null) ? (int) $params[$name] : 0;
    }

    /** @param array<string, mixed> $params */
    private static function stringParam(array $params, string $name): string
    {
        return is_scalar($params[$name] ?? null) ? (string) $params[$name] : '';
    }

    /** @param array<string, mixed> $params */
    private static function liveRecord(array $params): ServiceRecord
    {
        $record = (new ServiceStore())->find(self::serviceId($params));
        if ($record === null) {
            throw new ModuleException('This service has no CookiePal website yet. Run Create first.');
        }
        if ($record->isTerminated()) {
            throw new ModuleException(
                'This service\'s CookiePal website was terminated on ' . $record->terminatedAt . ' UTC.'
            );
        }

        return $record;
    }

    /**
     * POST /external/domain for a customer the client already has.
     *
     * @return string|null the domainId, or null when the customer no longer exists
     */
    private static function addDomainToCustomer(
        ApiClient $api,
        ServiceStore $store,
        string $customerId,
        string $domain,
        string $plan,
        int $serviceId,
        int $clientId,
        int $serverId,
        ?string $idempotencyKey
    ): ?string {
        try {
            $result = $api->addDomain($customerId, $domain, $plan, $idempotencyKey);
        } catch (ApiException $e) {
            self::refuseCreateInProgress($e);
            if ($e->is(409, 'DOMAIN_EXISTS')) {
                return self::confirmExistingDomain($api, $store, $customerId, $domain, $plan, $serviceId);
            }
            if ($e->is(409, 'DOMAIN_REGISTERED_ELSEWHERE')) {
                throw new ModuleException(self::elsewhereMessage($api, $store, $clientId, $serverId, $domain));
            }
            if ($e->is(404)) {
                return null;
            }
            throw $e;
        }

        // After the try: a 404 from a replay's plan call must fail the Create, not read as "the customer is gone".
        return self::createdDomainId($api, $store, $customerId, $result, $plan, $serviceId);
    }

    /**
     * The client's live service recorded on another WHMCS server, when this server's key owns its customer: the
     * service was moved to another server record, two server records hold the same agency key, or its row was
     * left at server 0 (ServiceStore::addServerId). Null when the key doesn't own it (401: another agency's
     * customer) or it's gone (404); then Create starts a new customer.
     */
    private static function ownedOnOtherServer(
        ApiClient $api,
        ServiceStore $store,
        int $clientId,
        int $serverId
    ): ?ServiceRecord {
        $other = $store->findLiveForClientOnOtherServer($clientId, $serverId);
        if ($other === null) {
            return null;
        }
        try {
            $api->getCustomer($other->customerId);
        } catch (ApiException $e) {
            if ($e->is(401) || $e->is(404)) {
                return null;
            }
            throw $e;
        }

        return $other;
    }

    /**
     * The domain is already on this customer: an earlier Create whose answer was lost, a second order for the same
     * website, or a website the client added themselves or another agency manages, which the GET doesn't list.
     * Only the first is completed, and on the product's plan.
     */
    private static function confirmExistingDomain(
        ApiClient $api,
        ServiceStore $store,
        string $customerId,
        string $domain,
        string $plan,
        int $serviceId
    ): string {
        $found = self::findDomain($api->getCustomer($customerId), $domain);
        if ($found === null) {
            // On the customer, but the GET lists only this agency's websites.
            throw new ModuleException(
                'The website ' . $domain . ' is already on this client\'s CookiePal customer, but it isn\'t linked '
                . 'to your agency: the client added it in CookiePal, or another agency manages it. The client can '
                . 'link it to your agency with your agency code ("Link to agency" in their CookiePal dashboard), '
                . 'then run Create again. Or contact CookiePal support (' . self::SUPPORT_EMAIL . ').'
            );
        }
        // A website terminated earlier stays on the customer for a day before it is deleted.
        if (self::isBeingRemoved($found)) {
            throw new ModuleException(
                'The website ' . $domain . ' is being removed from CookiePal, so it can\'t be added again yet. '
                . 'Try again tomorrow, or contact CookiePal support (' . self::SUPPORT_EMAIL . ').'
            );
        }
        // Inactive for another reason: nothing the module does reactivates it.
        if (!self::isUsable($found)) {
            throw new ModuleException(
                'The website ' . $domain . ' is already on this client\'s CookiePal customer, but it\'s inactive in '
                . 'CookiePal, so Create can\'t use it. Contact CookiePal support (' . self::SUPPORT_EMAIL . ') to '
                . 'reactivate or remove it, then run Create again.'
            );
        }
        $domainId = (string) $found['domainId'];
        self::refuseAnotherServicesWebsite($store, $customerId, $domainId, $serviceId);
        self::setPlan($api, $customerId, $domainId, $plan, self::CREATE_CANT_FINISH);

        return $domainId;
    }

    /**
     * 409 CREATE_IN_PROGRESS: an earlier call for the same website is still running. Running Create again sends the
     * same idempotency key, so it gets that call's answer once it has finished.
     */
    private static function refuseCreateInProgress(ApiException $e): void
    {
        if ($e->is(409, 'CREATE_IN_PROGRESS')) {
            throw new ModuleException('CookiePal is still setting up this website. Run Create again in a minute.');
        }
    }

    /** A website that another live service already has is never given to this one. */
    private static function refuseAnotherServicesWebsite(
        ServiceStore $store,
        string $customerId,
        string $domainId,
        int $serviceId
    ): void {
        $owner = $store->findOtherLiveForWebsite($customerId, $domainId, $serviceId);
        if ($owner !== null) {
            throw new ModuleException(
                'This website already belongs to service #' . $owner->serviceId . '. Terminate that service first, '
                . 'or cancel this order.'
            );
        }
    }

    /**
     * POST /external/customer for a client with no live CookiePal service. A 409 is never taken as
     * "this agency already has it": the API answers the same for a domain on any other customer,
     * and that customer must not end up on this service. A lost answer is recovered by the API instead:
     * the same idempotency key gets the first call's customer and website back as a 200.
     *
     * @param array<string, mixed> $params
     *
     * @return array{0: string, 1: string} customerId, domainId
     */
    private static function createCustomer(
        ApiClient $api,
        ServiceStore $store,
        array $params,
        int $serviceId,
        int $serverId,
        int $clientId,
        string $domain,
        string $plan,
        ?string $idempotencyKey
    ): array {
        $client = is_array($params['clientsdetails'] ?? null) ? $params['clientsdetails'] : [];
        $email = trim(self::stringParam($client, 'email'));
        if ($email === '') {
            throw new ModuleException('The client has no email address. Add one to the client profile first.');
        }
        $name = trim(self::stringParam($client, 'companyname'));
        if ($name === '') {
            $first = trim(self::stringParam($client, 'firstname'));
            $name = trim($first . ' ' . trim(self::stringParam($client, 'lastname')));
        }
        if ($name === '') {
            $name = $email;
        }

        try {
            $result = $api->createCustomer($name, $email, $domain, $plan, $idempotencyKey);
        } catch (ApiException $e) {
            self::refuseCreateInProgress($e);
            $elsewhere = $e->is(409, 'DOMAIN_REGISTERED_ELSEWHERE');
            if (!$elsewhere && !$e->is(409, 'USER_EXISTS')) {
                throw $e;
            }
            // CookiePal deletes a terminated customer a day later; until then it holds the domain and the email.
            if ($elsewhere) {
                throw new ModuleException(self::elsewhereMessage($api, $store, $clientId, $serverId, $domain));
            }
            $elsewhereLive = $clientId > 0 ? $store->findLiveForClientOnOtherServer($clientId, $serverId) : null;
            if ($elsewhereLive !== null) {
                // This server's key couldn't use that service's customer: another key owns it, or it is gone.
                $through = 'The email ' . $email . ' already has a CookiePal account through this client\'s service #'
                    . $elsewhereLive->serviceId;
                if ($elsewhereLive->serverId === 0) {
                    // A row from before the table had server_id, of a service WHMCS has on no server now.
                    throw new ModuleException(
                        $through . ', which WHMCS no longer has on a server, and this server\'s API key couldn\'t use '
                        . 'that account. Contact CookiePal support (' . self::SUPPORT_EMAIL . ') with both service IDs.'
                    );
                }
                throw new ModuleException(
                    $through . ', which is on another CookiePal server (WHMCS server #' . $elsewhereLive->serverId
                    . '), and this server\'s API key couldn\'t use that account. If the two servers use different '
                    . 'API keys, put the client\'s CookiePal products on the same server. Otherwise contact CookiePal '
                    . 'support (' . self::SUPPORT_EMAIL . ') with both service IDs.'
                );
            }
            $recent = self::recentlyTerminated($store, $clientId, null);
            $state = $recent !== null ? self::recentCustomerState($api, $recent->customerId) : 'unknown';
            if ($recent !== null && $state === 'removing') {
                throw new ModuleException(self::stillBeingRemovedMessage($recent));
            }
            if ($recent !== null && $state === 'kept') {
                // Terminate removed only the website: the customer has other websites, so its user stays.
                throw new ModuleException(
                    'The email ' . $email . ' belongs to the CookiePal customer of this client\'s service #'
                    . $recent->serviceId . ', which CookiePal kept when that service was terminated because it has '
                    . 'other websites. Contact CookiePal support (' . self::SUPPORT_EMAIL . ') with both service IDs.'
                );
            }
            throw new ModuleException(
                'The email ' . $email . ' already has its own CookiePal account. Ask CookiePal support ('
                . self::SUPPORT_EMAIL . ') to link that account to your agency, then run Create again.'
            );
        }

        $customerId = $result['customerId'] ?? null;
        if (!is_string($customerId) || $customerId === '') {
            throw new ApiException(201, 'CookiePal returned no customerId.', ApiException::BAD_RESPONSE);
        }

        return [$customerId, self::createdDomainId($api, $store, $customerId, $result, $plan, $serviceId)];
    }

    /**
     * The `domain.domainId` of a create's answer, once the website can be saved. Call it straight after the
     * create: it reads that call's status.
     *
     * A 201 is a new website on the plan sent. A 200 replays an earlier call that had the same key: the website
     * is the one that call made, on the plan it has now, because CookiePal doesn't apply the plan sent again.
     * It is completed like a domain found on the customer (confirmExistingDomain): refused when another service
     * has it, then moved to this Create's plan when it's on another. Either failure is thrown before anything is
     * saved, so running Create again replays the answer and tries again.
     *
     * @param array<mixed> $result
     */
    private static function createdDomainId(
        ApiClient $api,
        ServiceStore $store,
        string $customerId,
        array $result,
        string $plan,
        int $serviceId
    ): string {
        $domainId = self::domainIdFrom($result);
        if ($api->lastStatus() !== 200) {
            return $domainId;
        }
        self::refuseAnotherServicesWebsite($store, $customerId, $domainId, $serviceId);
        if (Plan::fromApi($result['domain']['plan'] ?? null) !== $plan) {
            self::setPlan($api, $customerId, $domainId, $plan, self::CREATE_CANT_FINISH);
        }

        return $domainId;
    }

    /** The client's service for this domain (or any, for a null domain) terminated in the last two days. */
    private static function recentlyTerminated(ServiceStore $store, int $clientId, ?string $domain): ?ServiceRecord
    {
        return $clientId > 0
            ? $store->findTerminatedForClientSince($clientId, ServiceStore::now(-self::REMOVAL_WINDOW_SECONDS), $domain)
            : null;
    }

    /**
     * For a 409 DOMAIN_REGISTERED_ELSEWHERE: the client's own website being removed, or kept by CookiePal when its
     * service was terminated, or another account's.
     */
    private static function elsewhereMessage(
        ApiClient $api,
        ServiceStore $store,
        int $clientId,
        int $serverId,
        string $domain
    ): string {
        $recent = self::recentlyTerminated($store, $clientId, $domain);
        $state = $recent !== null ? self::terminatedWebsiteState($api, $recent, $serverId) : null;
        if ($recent === null || $state === 'unlinked') {
            // Not the client's recent website, or one that is no longer this agency's.
            return self::registeredElsewhereMessage($domain);
        }
        if ($state === 'kept') {
            return 'This client\'s CookiePal service #' . $recent->serviceId . ' was terminated on '
                . $recent->terminatedAt . ' UTC, but CookiePal kept its website ' . $recent->domainId
                . ' (the Activity Log says why). Contact CookiePal support (' . self::SUPPORT_EMAIL . ') with service #'
                . $recent->serviceId . '\'s ID.';
        }

        return self::stillBeingRemovedMessage($recent);
    }

    /**
     * What became of a recently terminated service's website:
     * - 'removing': it, or its customer, is scheduled for deletion, or the customer is gone (404). A failed read
     *   counts too, which keeps the message shown before this check, as does another server's key that can't see it.
     * - 'kept': still on its customer and neither is scheduled: CookiePal refused to delete it.
     * - 'unlinked': no longer this agency's: the customer GET doesn't list it, or answers that the customer isn't
     *   linked. Only with the key of the server it was created on: another server's key may be another agency's.
     *
     * @return 'removing'|'kept'|'unlinked'
     */
    private static function terminatedWebsiteState(ApiClient $api, ServiceRecord $recent, int $serverId): string
    {
        try {
            $customer = $api->getCustomer($recent->customerId);
        } catch (ApiException $e) {
            $unlinked = $recent->serverId === $serverId && self::isUnlinked($e, self::CUSTOMER_NOT_LINKED);

            return $unlinked ? 'unlinked' : 'removing';
        }
        if (self::isScheduled($customer)) {
            return 'removing';
        }
        $website = self::findDomain($customer, $recent->domainId);
        if ($website === null) {
            return $recent->serverId === $serverId ? 'unlinked' : 'removing';
        }

        return self::isBeingRemoved($website) ? 'removing' : 'kept';
    }

    private static function stillBeingRemovedMessage(ServiceRecord $recent): string
    {
        return 'This client\'s CookiePal service #' . $recent->serviceId
            . ' was terminated on ' . $recent->terminatedAt
            . ' UTC, and CookiePal is still removing it, which takes about a day. Run Create again after that, '
            . 'or contact CookiePal support (' . self::SUPPORT_EMAIL . ').';
    }

    /**
     * What became of a recently terminated service's customer:
     * - 'removing': gone (404), or scheduled for deletion (the customer's own `scheduledDeletion`).
     *   A failed read counts too, which keeps the message shown before this check.
     * - 'kept': not scheduled for deletion. Its websites don't tell: the GET lists only this agency's, so a
     *   customer kept by websites the agency doesn't manage can list none that are active.
     * - 'unknown': this key doesn't own it (401), so it says nothing about this agency's customers.
     *
     * @return 'removing'|'kept'|'unknown'
     */
    private static function recentCustomerState(ApiClient $api, string $customerId): string
    {
        try {
            $customer = $api->getCustomer($customerId);
        } catch (ApiException $e) {
            return $e->is(401) ? 'unknown' : 'removing';
        }

        return self::isScheduled($customer) ? 'removing' : 'kept';
    }

    /**
     * The customer is scheduled for deletion: its own `scheduledDeletion`, as deleting a customer leaves its websites
     * inactive without a date.
     *
     * @param array<mixed> $customer
     */
    private static function isScheduled(array $customer): bool
    {
        $scheduled = $customer['scheduledDeletion'] ?? null;

        return is_string($scheduled) && $scheduled !== '';
    }

    /** Saves the new ids, and leaves them in the Activity Log if the save fails. */
    private static function saveCreated(
        ServiceStore $store,
        int $serviceId,
        int $serverId,
        int $clientId,
        string $customerId,
        string $domainId
    ): void {
        try {
            $store->save($serviceId, $serverId, $clientId, $customerId, $domainId);
        } catch (\Throwable $e) {
            Logger::activity(
                'service #' . $serviceId . ' got CookiePal customer ' . $customerId . ' and website ' . $domainId
                . ', but the module couldn\'t save them: ' . $e->getMessage()
            );
            throw $e;
        }
    }

    /**
     * PUT the plan. A conflict, or a website or customer no longer this agency's, is a clear message.
     *
     * @param string $notHeld what that means for the action: "so its plan can't change", or for Create
     *     CREATE_CANT_FINISH
     */
    private static function setPlan(
        ApiClient $api,
        string $customerId,
        string $domainId,
        string $plan,
        string $notHeld
    ): void {
        try {
            $api->setPlan($customerId, $domainId, $plan);
        } catch (ApiException $e) {
            $message = $e->getStatus() === 409 ? (self::PLAN_CONFLICTS[$e->getErrorCode()] ?? null) : null;
            $message ??= self::notHeldMessage($e, $customerId, $domainId, $notHeld);
            if ($message !== null) {
                throw new ModuleException($message);
            }
            throw $e;
        }
    }

    /** Runs a DELETE; a 404 means it is already gone. */
    private static function ignoreNotFound(callable $delete): void
    {
        try {
            $delete();
        } catch (ApiException $e) {
            if (!$e->is(404)) {
                throw $e;
            }
        }
    }

    private static function registeredElsewhereMessage(string $domain): string
    {
        return 'The domain ' . $domain . ' is already registered to another CookiePal account. The customer can '
            . 'remove it from that account, or ask CookiePal support (' . self::SUPPORT_EMAIL . ') to move it '
            . 'to your agency.';
    }

    /**
     * The `domain.domainId` of a create answer.
     *
     * @param array<mixed> $result
     */
    private static function domainIdFrom(array $result): string
    {
        $domain = $result['domain'] ?? null;
        $domainId = is_array($domain) ? ($domain['domainId'] ?? null) : null;
        if (!is_string($domainId) || $domainId === '') {
            throw new ApiException(201, 'CookiePal returned no domainId.', ApiException::BAD_RESPONSE);
        }

        return $domainId;
    }

    /**
     * @param array<mixed> $customer
     *
     * @return list<array<mixed>>
     */
    private static function domainsOf(array $customer): array
    {
        $domains = $customer['domains'] ?? [];

        return is_array($domains) ? array_values(array_filter($domains, 'is_array')) : [];
    }

    /**
     * @param array<mixed> $customer
     *
     * @return array<mixed>|null
     */
    private static function findDomain(array $customer, string $domainId): ?array
    {
        foreach (self::domainsOf($customer) as $domain) {
            if (is_string($domain['domainId'] ?? null) && strcasecmp($domain['domainId'], $domainId) === 0) {
                return $domain;
            }
        }

        return null;
    }

    /**
     * Scheduled for deletion. Not every inactive website is: CookiePal deactivates websites for other
     * reasons too, and such a website stays until something deletes it.
     *
     * @param array<mixed> $domain
     */
    private static function isBeingRemoved(array $domain): bool
    {
        return self::websiteFacts($domain)['scheduledDeletion'] !== null;
    }

    /**
     * Active and not scheduled for deletion: a website that keeps its customer. A domain without `status`
     * is active.
     *
     * @param array<mixed> $domain
     */
    private static function isUsable(array $domain): bool
    {
        $facts = self::websiteFacts($domain);

        return $facts['active'] && $facts['scheduledDeletion'] === null;
    }

    /**
     * What both views show, from one domain item of GET /external/customers/{c}.
     *
     * @param array<mixed> $domain
     *
     * @return array{handler: string, plan: string, verification: string, installed: bool, suspended: bool,
     *     active: bool, scheduledDeletion: string|null}
     */
    private static function websiteFacts(array $domain): array
    {
        $verification = is_string($domain['verification'] ?? null) ? $domain['verification'] : 'not_verified';
        $scheduled = $domain['scheduledDeletion'] ?? null;

        return [
            'handler' => is_string($domain['handler'] ?? null) ? $domain['handler'] : '',
            'plan' => Plan::fromApi($domain['plan'] ?? null),
            'verification' => $verification,
            'installed' => $verification === 'verified',
            'suspended' => ($domain['suspended'] ?? false) === true,
            'active' => ($domain['status'] ?? 'active') === 'active',
            'scheduledDeletion' => is_string($scheduled) && $scheduled !== '' ? $scheduled : null,
        ];
    }

    private static function h(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
