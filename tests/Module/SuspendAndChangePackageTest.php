<?php

declare(strict_types=1);

namespace CookiePal\Tests\Module;

use CookiePal\Tests\Support\ModuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Suspend, unsuspend and change package. */
final class SuspendAndChangePackageTest extends ModuleTestCase
{
    public function testSuspendPutsTheSuspension(): void
    {
        $this->seedService();
        $this->transport->expect('PUT', $this->domainPath('/suspension'), 200, [
            'customerId' => self::CUSTOMER, 'domainId' => 'example.com', 'suspended' => true, 'changed' => true,
        ]);

        $this->assertSame('success', cookiepal_SuspendAccount($this->params()));
        $this->assertNull($this->transport->requests[0]['body']);
    }

    public function testSuspendingASuspendedWebsiteIsSuccess(): void
    {
        $this->seedService();
        $this->transport->expect('PUT', $this->domainPath('/suspension'), 200, [
            'customerId' => self::CUSTOMER, 'domainId' => 'example.com', 'suspended' => true, 'changed' => false,
        ]);

        $this->assertSame('success', cookiepal_SuspendAccount($this->params()));
    }

    public function testSuspendingAWebsiteScheduledForDeletionIsAClearMessage(): void
    {
        $this->seedService();
        $this->transport->expect('PUT', $this->domainPath('/suspension'), 409, [
            'message' => 'Domain is scheduled for deletion', 'code' => 'SCHEDULED_FOR_DELETION',
        ]);

        $this->assertSame(
            "This CookiePal website is scheduled for deletion, so it can't be suspended.",
            cookiepal_SuspendAccount($this->params())
        );
    }

    public function testSuspendWithoutAWebsiteIsAClearMessage(): void
    {
        $this->assertSame(
            'This service has no CookiePal website yet. Run Create first.',
            cookiepal_SuspendAccount($this->params())
        );
    }

    public function testSuspendOnATerminatedServiceIsAClearMessage(): void
    {
        $this->seedService(terminatedAt: '2026-11-21 09:00:00');

        $this->assertSame(
            "This service's CookiePal website was terminated on 2026-11-21 09:00:00 UTC.",
            cookiepal_SuspendAccount($this->params())
        );
    }

    /** @return array<string, array{string, string, string, int, array<string, string>}> */
    public static function websiteNotHeldAnswers(): array
    {
        $notHeld = ['message' => 'domain not found', 'code' => 'DOMAIN_NOT_FOUND'];
        $unlinked = ['message' => 'This website is not linked to your agency.'];
        $suspend = ['cookiepal_SuspendAccount', 'PUT', "it can't be suspended"];
        $unsuspend = ['cookiepal_UnsuspendAccount', 'DELETE', "it can't be unsuspended"];
        $plan = ['cookiepal_ChangePackage', 'PUT', "its plan can't change"];

        return [
            'suspend, not on the customer or not the agency\'s' => [...$suspend, 404, $notHeld],
            'suspend, unlinked, from an older API' => [...$suspend, 401, $unlinked],
            'unsuspend, not on the customer or not the agency\'s' => [...$unsuspend, 404, $notHeld],
            'unsuspend, unlinked, from an older API' => [...$unsuspend, 401, $unlinked],
            'change package, not on the customer or not the agency\'s' => [...$plan, 404, $notHeld],
            'change package, unlinked, from an older API' => [...$plan, 401, $unlinked],
        ];
    }

    /** @param array<string, string> $answer */
    #[DataProvider('websiteNotHeldAnswers')]
    public function testAWebsiteNotOnTheCustomerOrNotTheAgencysIsAClearMessage(
        string $action,
        string $method,
        string $outcome,
        int $status,
        array $answer
    ): void {
        $this->seedService();
        $path = $action === 'cookiepal_ChangePackage' ? '/plan' : '/suspension';
        $this->transport->expect($method, $this->domainPath($path), $status, $answer);

        $this->assertSame(
            'The website example.com is no longer on this CookiePal customer, or no longer linked to your agency, so '
            . $outcome . '. Click Refresh status for what to do.',
            $action($this->params())
        );
    }

    public function testUnsuspendDeletesTheSuspension(): void
    {
        $this->seedService();
        $this->transport->expect('DELETE', $this->domainPath('/suspension'), 200, [
            'customerId' => self::CUSTOMER, 'domainId' => 'example.com', 'suspended' => false, 'changed' => true,
        ]);

        $this->assertSame('success', cookiepal_UnsuspendAccount($this->params()));
    }

    public function testUnsuspendingAWebsiteScheduledForDeletionIsAClearMessage(): void
    {
        $this->seedService();
        $this->transport->expect('DELETE', $this->domainPath('/suspension'), 409, [
            'message' => 'Domain is scheduled for deletion', 'code' => 'SCHEDULED_FOR_DELETION',
        ]);

        $this->assertSame(
            "This CookiePal website is scheduled for deletion, so it can't be unsuspended.",
            cookiepal_UnsuspendAccount($this->params())
        );
    }

    public function testUnsuspendReportsAnyOtherConflictAsItIs(): void
    {
        $this->seedService();
        $this->transport->expect('DELETE', $this->domainPath('/suspension'), 409, ['message' => 'Conflict']);

        $this->assertSame('CookiePal API error (409): Conflict', cookiepal_UnsuspendAccount($this->params()));
    }

    /** @return array<string, array{string, string, string}> */
    public static function customerNotLinkedActions(): array
    {
        return [
            'suspend' => ['cookiepal_SuspendAccount', 'PUT', "it can't be suspended"],
            'unsuspend' => ['cookiepal_UnsuspendAccount', 'DELETE', "it can't be unsuspended"],
            'change package' => ['cookiepal_ChangePackage', 'PUT', "its plan can't change"],
        ];
    }

    #[DataProvider('customerNotLinkedActions')]
    public function testACustomerNotLinkedToTheAgencyIsAClearMessage(
        string $action,
        string $method,
        string $outcome
    ): void {
        $this->seedService();
        $path = $action === 'cookiepal_ChangePackage' ? '/plan' : '/suspension';
        $this->transport->expect($method, $this->domainPath($path), 401, [
            'message' => 'Customer does not belong to this agency',
        ]);

        $this->assertSame(
            'CookiePal customer ' . self::CUSTOMER . " isn't linked to this server's agency, so " . $outcome
            . '. Click Refresh status for what to do.',
            $action($this->params())
        );
    }

    public function testAnyOtherUnauthorizedAnswerIsReportedAsItIs(): void
    {
        $this->seedService();
        $this->transport->expect('DELETE', $this->domainPath('/suspension'), 401, ['message' => 'Unauthorized']);

        $this->assertStringStartsWith(
            'CookiePal received no API key (401).',
            cookiepal_UnsuspendAccount($this->params())
        );
    }

    public function testChangePackagePutsTheNewPlan(): void
    {
        $this->seedService();
        $this->transport->expect('PUT', $this->domainPath('/plan'), 200, [
            'customerId' => self::CUSTOMER, 'domainId' => 'example.com', 'plan' => 'business', 'changed' => true,
        ]);

        $this->assertSame('success', cookiepal_ChangePackage($this->params(['configoption1' => 'business'])));
        $this->assertSame(['plan' => 'business'], $this->transport->requests[0]['json']);
    }

    public function testChangePackageUsesThePlanConfigurableOption(): void
    {
        $this->seedService();
        $this->transport->expect('PUT', $this->domainPath('/plan'), 200, [
            'customerId' => self::CUSTOMER, 'domainId' => 'example.com', 'plan' => 'free', 'changed' => true,
        ]);

        cookiepal_ChangePackage($this->params(['configoptions' => ['plan' => 'free']]));

        $this->assertSame(['plan' => 'free'], $this->transport->requests[0]['json']);
    }

    public function testAnInvalidPlanConfigurableOptionIsRefused(): void
    {
        $this->seedService();

        $this->assertSame(
            'The "Plan" configurable option is "Gold". Its values must be free, starter, growth or business.',
            cookiepal_ChangePackage($this->params(['configoptions' => ['Plan' => 'Gold']]))
        );
    }

    /** @return list<array{string, string}> */
    public static function planConflicts(): array
    {
        return [
            ['SCHEDULED_FOR_DELETION', "This CookiePal website is scheduled for deletion, so its plan can't change."],
            [
                'PLAN_NOT_MANAGED_BY_AGENCY',
                "The customer pays for this website's plan in CookiePal themselves, so WHMCS can't change it.",
            ],
            ['FREE_PLAN_OVER_LIMIT', 'This website has more traffic than the free plan allows. Choose a paid plan.'],
            ['PLAN_CHANGE_CONFLICT', 'Another plan change for this website was in progress. Try again in a minute.'],
        ];
    }

    #[DataProvider('planConflicts')]
    public function testEachPlanConflictIsAClearMessage(string $code, string $message): void
    {
        $this->seedService();
        $this->transport->expect('PUT', $this->domainPath('/plan'), 409, ['message' => 'conflict', 'code' => $code]);

        $this->assertSame($message, cookiepal_ChangePackage($this->params(['configoption1' => 'free'])));
    }

    public function testChangePackageReportsABadPlan(): void
    {
        $this->seedService();
        $this->transport->expect(
            'PUT',
            $this->domainPath('/plan'),
            400,
            ['message' => 'invalid parameter value: plan']
        );

        $this->assertSame(
            'CookiePal API error (400): invalid parameter value: plan',
            cookiepal_ChangePackage($this->params())
        );
    }
}
