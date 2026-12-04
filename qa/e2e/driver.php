<?php
/**
 * CookiePal WHMCS end-to-end harness: the WHMCS side.
 *
 * Runs inside the local WHMCS container (run.mjs copies it to /tmp/cp-e2e/driver.php) and drives WHMCS
 * through its internal API (localAPI): no browser, no WHMCS API credentials.
 * Reads one JSON command on stdin and prints one JSON line on stdout: {"ok":true,...} or {"ok":false,"error":...}.
 *
 * Safety:
 * - Anything that makes the module call CookiePal (module commands, AcceptOrder with autosetup, test connection,
 *   setting the server's key) runs only with E2E_LIVE=1 in the environment, which run.mjs sets only for --live.
 * - Every such command first checks that the CookiePal server's hostname is exactly dev-agency-api.cookiepal.io.
 *   An empty hostname would mean production to the module, so it is refused too.
 * - The staging key arrives in the COOKIEPAL_STG_API_KEY environment variable and is never printed.
 */

declare(strict_types=1);

const STAGING_HOST = 'dev-agency-api.cookiepal.io';
const PRODUCT_PREFIX = 'E2E CookiePal ';
const PLANS = ['free', 'starter', 'growth', 'business'];

ob_start();
require '/var/www/html/init.php';
ob_end_clean();

use WHMCS\Database\Capsule;

function out(array $data): void
{
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    exit(0);
}

function fail(string $error, array $extra = []): void
{
    out(['ok' => false, 'error' => $error] + $extra);
}

function api(string $command, array $args): array
{
    $adminUser = getenv('WHMCS_ADMIN_USER') ?: null;
    $result = localAPI($command, $args, $adminUser);

    return is_array($result) ? $result : ['result' => 'error', 'message' => 'localAPI returned ' . gettype($result)];
}

function isLive(): bool
{
    return getenv('E2E_LIVE') === '1';
}

/** The one CookiePal server, which must be the staging host. */
function cookiepalServer(): object
{
    $servers = Capsule::table('tblservers')->where('type', 'cookiepal')->get();
    if (count($servers) !== 1) {
        fail('Expected exactly one CookiePal server in WHMCS, found ' . count($servers) . '.');
    }

    return $servers[0];
}

function requireStaging(object $server): void
{
    if (strtolower(trim((string) $server->hostname)) !== STAGING_HOST) {
        fail('The CookiePal server\'s hostname is "' . $server->hostname . '", not ' . STAGING_HOST
            . '. Refusing: an empty or other hostname can reach production.');
    }
}

function requireLive(string $what): object
{
    if (!isLive()) {
        fail($what . ' calls CookiePal and runs only with --live.');
    }
    $server = cookiepalServer();
    requireStaging($server);

    return $server;
}

function serverGroupId(int $serverId): int
{
    return (int) Capsule::table('tblservergroupsrel')->where('serverid', $serverId)->value('groupid');
}

function moduleRow(int $serviceId): ?array
{
    if (!Capsule::schema()->hasTable('mod_cookiepal_services')) {
        return null;
    }
    $row = Capsule::table('mod_cookiepal_services')->where('service_id', $serviceId)->first();

    return $row === null ? null : (array) $row;
}

function serviceView(int $serviceId): array
{
    $r = api('GetClientsProducts', ['serviceid' => $serviceId]);
    $p = $r['products']['product'][0] ?? null;

    return [
        'found' => $p !== null,
        'status' => $p['status'] ?? null,
        'domain' => $p['domain'] ?? null,
        'pid' => isset($p['pid']) ? (int) $p['pid'] : null,
        'clientid' => isset($p['clientid']) ? (int) $p['clientid'] : null,
        'module' => moduleRow($serviceId),
    ];
}

$input = json_decode((string) stream_get_contents(STDIN), true);
if (!is_array($input) || !is_string($input['cmd'] ?? null)) {
    fail('Send {"cmd": ...} as JSON on stdin.');
}
$a = $input;

switch ($a['cmd']) {
    case 'info':
        $server = cookiepalServer();
        $mail = Capsule::table('tblconfiguration')->whereIn('setting', ['MailType', 'SMTPHost', 'SMTPPort', 'ModuleDebugMode'])
            ->pluck('value', 'setting');
        $gateways = api('GetPaymentMethods', []);
        out([
            'ok' => true,
            'version' => Capsule::table('tblconfiguration')->where('setting', 'Version')->value('value'),
            'server' => [
                'id' => (int) $server->id,
                'name' => $server->name,
                'hostname' => $server->hostname,
                'isStaging' => strtolower(trim((string) $server->hostname)) === STAGING_HOST,
                'secure' => $server->secure,
                'hasPassword' => (string) $server->password !== '',
                'groupId' => serverGroupId((int) $server->id),
            ],
            'paymentMethods' => array_map(
                fn ($m) => $m['module'],
                $gateways['paymentmethods']['paymentmethod'] ?? []
            ),
            'mailType' => $mail['MailType'] ?? null,
            'smtpHost' => $mail['SMTPHost'] ?? null,
            'smtpPort' => $mail['SMTPPort'] ?? null,
            'moduleLog' => ($mail['ModuleDebugMode'] ?? '') === 'on',
            'moduleTable' => Capsule::schema()->hasTable('mod_cookiepal_services'),
            'live' => isLive(),
        ]);

    case 'ensure-products':
        // One hidden, free, never-auto-setup product per plan, named "E2E CookiePal <Plan>". Created once, then reused.
        $server = cookiepalServer();
        $groupId = serverGroupId((int) $server->id);
        if ($groupId === 0) {
            fail('The CookiePal server is in no server group; products need one.');
        }
        $gid = (int) Capsule::table('tblproductgroups')->orderBy('id')->value('id');
        if ($gid === 0) {
            fail('WHMCS has no product group; create one first.');
        }
        $products = [];
        $created = [];
        foreach (PLANS as $plan) {
            $name = PRODUCT_PREFIX . ucfirst($plan);
            $pid = (int) Capsule::table('tblproducts')->where('name', $name)->value('id');
            if ($pid === 0) {
                $r = api('AddProduct', [
                    'name' => $name,
                    'gid' => $gid,
                    'type' => 'other',
                    'paytype' => 'free',
                    'hidden' => true,
                    'showdomainoptions' => true,
                    'module' => 'cookiepal',
                    'servergroupid' => $groupId,
                    'configoption1' => $plan,
                    'autosetup' => '',
                ]);
                if (($r['result'] ?? '') !== 'success') {
                    fail('AddProduct ' . $name . ': ' . ($r['message'] ?? 'unknown error'));
                }
                $pid = (int) $r['pid'];
                $created[] = $name;
            }
            $row = Capsule::table('tblproducts')->where('id', $pid)->first();
            if ($row->servertype !== 'cookiepal' || $row->configoption1 !== $plan || (int) $row->servergroup !== $groupId) {
                fail('Product ' . $name . ' (#' . $pid . ') is not set up as expected: module ' . $row->servertype
                    . ', plan ' . $row->configoption1 . ', server group ' . $row->servergroup . '.');
            }
            $products[$plan] = $pid;
        }
        out(['ok' => true, 'products' => $products, 'created' => $created]);

    case 'add-client':
        $r = api('AddClient', [
            'firstname' => $a['firstname'],
            'lastname' => $a['lastname'],
            'companyname' => $a['companyname'] ?? '',
            'email' => $a['email'],
            'address1' => '1 Test Street',
            'city' => 'London',
            'state' => 'London',
            'postcode' => 'SW1A 1AA',
            'country' => 'GB',
            'phonenumber' => '+44 20 7946 0000',
            'password2' => bin2hex(random_bytes(16)),
            'noemail' => (bool) ($a['noemail'] ?? true),
            'skipvalidation' => true,
        ]);
        if (($r['result'] ?? '') !== 'success') {
            fail('AddClient: ' . ($r['message'] ?? 'unknown error'));
        }
        out(['ok' => true, 'clientid' => (int) $r['clientid']]);

    case 'add-order':
        // Needs an active payment gateway: WHMCS requires paymentmethod in its system format (e.g. "mailin").
        $args = [
            'clientid' => (int) $a['clientid'],
            'pid' => [(int) $a['pid']],
            'domain' => [(string) $a['domain']],
            'paymentmethod' => (string) ($a['paymentmethod'] ?? ''),
            'noinvoice' => true,
            'noinvoiceemail' => true,
            'noemail' => (bool) ($a['noemail'] ?? true),
        ];
        $r = api('AddOrder', $args);
        if (($r['result'] ?? '') !== 'success') {
            fail('AddOrder: ' . ($r['message'] ?? 'unknown error'));
        }
        $serviceIds = array_map('intval', array_filter(explode(',', (string) ($r['serviceids'] ?? $r['productids'] ?? ''))));
        out(['ok' => true, 'orderid' => (int) $r['orderid'], 'serviceids' => $serviceIds]);

    case 'accept-order':
        $autosetup = (bool) ($a['autosetup'] ?? false);
        if ($autosetup) {
            requireLive('AcceptOrder with autosetup');
        }
        $r = api('AcceptOrder', [
            'orderid' => (int) $a['orderid'],
            'autosetup' => $autosetup,
            'sendemail' => (bool) ($a['sendemail'] ?? false),
        ]);
        out(['ok' => ($r['result'] ?? '') === 'success', 'message' => $r['message'] ?? null]);

    case 'module':
        // ModuleCreate, ModuleSuspend, ModuleUnsuspend, ModuleChangePackage, ModuleTerminate, ModuleCustom.
        $map = [
            'create' => 'ModuleCreate',
            'suspend' => 'ModuleSuspend',
            'unsuspend' => 'ModuleUnsuspend',
            'changepackage' => 'ModuleChangePackage',
            'terminate' => 'ModuleTerminate',
            'custom' => 'ModuleCustom',
        ];
        $command = $map[$a['action'] ?? ''] ?? null;
        if ($command === null) {
            fail('Unknown module action ' . json_encode($a['action'] ?? null));
        }
        requireLive($command);
        $args = ['serviceid' => (int) $a['serviceid']];
        if ($command === 'ModuleSuspend') {
            $args['suspendreason'] = 'WHMCS e2e';
        }
        if ($command === 'ModuleCustom') {
            $args['func_name'] = (string) $a['func'];
        }
        $r = api($command, $args);
        out([
            'ok' => ($r['result'] ?? '') === 'success',
            'message' => $r['message'] ?? null,
            'service' => serviceView((int) $a['serviceid']),
        ]);

    case 'change-product':
        $r = api('UpdateClientProduct', ['serviceid' => (int) $a['serviceid'], 'pid' => (int) $a['pid']]);
        out(['ok' => ($r['result'] ?? '') === 'success', 'message' => $r['message'] ?? null]);

    case 'service':
        out(['ok' => true, 'service' => serviceView((int) $a['serviceid'])]);

    case 'client-services':
        $r = api('GetClientsProducts', ['clientid' => (int) $a['clientid'], 'limitnum' => 100]);
        $list = [];
        foreach ($r['products']['product'] ?? [] as $p) {
            $list[] = ['id' => (int) $p['id'], 'status' => $p['status'], 'domain' => $p['domain'], 'module' => moduleRow((int) $p['id'])];
        }
        out(['ok' => true, 'services' => $list]);

    case 'sso-token':
        // A one-use, 60-second WHMCS client-area sign-in. The URL is for the browser only; never logged.
        $args = ['client_id' => (int) $a['clientid']];
        if (!empty($a['serviceid'])) {
            $args['destination'] = 'clientarea:product_details';
            $args['service_id'] = (int) $a['serviceid'];
        } else {
            $args['destination'] = 'clientarea:services';
        }
        $r = api('CreateSsoToken', $args);
        if (($r['result'] ?? '') !== 'success') {
            fail('CreateSsoToken: ' . ($r['message'] ?? 'unknown error'));
        }
        out(['ok' => true, 'url' => $r['redirect_url']]);

    case 'test-connection':
        // Calls the module's TestConnection the way the server page does, with the server's key or a wrong one.
        $server = requireLive('TestConnection');
        require_once '/var/www/html/modules/servers/cookiepal/cookiepal.php';
        $key = ($a['key'] ?? 'server') === 'wrong'
            ? 'cpk_e2e_obviously_wrong_' . bin2hex(random_bytes(4))
            : (string) decrypt((string) $server->password);
        $r = cookiepal_TestConnection([
            'serverid' => (int) $server->id,
            'serverhostname' => (string) $server->hostname,
            'serverpassword' => $key,
            'serversecure' => true,
        ]);
        out(['ok' => true, 'success' => (bool) ($r['success'] ?? false), 'error' => (string) ($r['error'] ?? '')]);

    case 'set-server-key':
        $server = requireLive('Setting the server key');
        $key = (string) getenv('COOKIEPAL_STG_API_KEY');
        if ($key === '') {
            fail('COOKIEPAL_STG_API_KEY is empty.');
        }
        $same = decrypt((string) $server->password) === $key;
        if (!$same) {
            Capsule::table('tblservers')->where('id', $server->id)->update(['password' => encrypt($key)]);
        }
        out(['ok' => true, 'changed' => !$same]);

    case 'module-log':
        $since = (int) ($a['sinceId'] ?? 0);
        $rows = Capsule::table('tblmodulelog')->where('id', '>', $since)->where('module', 'cookiepal')->orderBy('id')->get();
        $key = (string) getenv('COOKIEPAL_STG_API_KEY');
        $actions = [];
        $leaks = 0;
        foreach ($rows as $row) {
            $actions[] = $row->action;
            $text = $row->request . "\n" . $row->response . "\n" . $row->arrdata;
            if ($key !== '' && str_contains($text, $key)) {
                $leaks++;
            }
        }
        out([
            'ok' => true,
            'maxId' => (int) Capsule::table('tblmodulelog')->max('id'),
            'count' => count($actions),
            'actions' => array_count_values($actions),
            'rowsWithKey' => $leaks,
            'keyChecked' => $key !== '',
        ]);

    case 'cleanup-unprovisioned':
        // Dry-run cleanup: removes a client's orders and the client, only when no service of theirs ever reached
        // CookiePal (no mod_cookiepal_services row). An order accepted without autosetup leaves an Active service
        // with no row; the module's Terminate returns success without a call for those, and this makes no
        // module call anyway: services are marked Cancelled first, then the orders and client are deleted.
        $clientId = (int) $a['clientid'];
        $services = api('GetClientsProducts', ['clientid' => $clientId, 'limitnum' => 100])['products']['product'] ?? [];
        foreach ($services as $p) {
            if (moduleRow((int) $p['id']) !== null) {
                fail('Client #' . $clientId . ' has service #' . $p['id'] . ' with a CookiePal record; '
                    . 'terminate it with --live instead.');
            }
        }
        foreach ($services as $p) {
            $r = api('UpdateClientProduct', ['serviceid' => (int) $p['id'], 'status' => 'Cancelled']);
            if (($r['result'] ?? '') !== 'success') {
                fail('UpdateClientProduct #' . $p['id'] . ' to Cancelled: ' . ($r['message'] ?? 'unknown error'));
            }
        }
        $orders = api('GetOrders', ['userid' => $clientId, 'limitnum' => 100])['orders']['order'] ?? [];
        foreach ($orders as $o) {
            // WHMCS deletes only Cancelled or Fraud orders, and CancelOrder takes only Pending ones.
            if (!in_array($o['status'], ['Cancelled', 'Fraud'], true)) {
                if ($o['status'] !== 'Pending') {
                    $r = api('PendingOrder', ['orderid' => (int) $o['id']]);
                    if (($r['result'] ?? '') !== 'success') {
                        fail('PendingOrder #' . $o['id'] . ': ' . ($r['message'] ?? 'unknown error'));
                    }
                }
                $r = api('CancelOrder', ['orderid' => (int) $o['id'], 'noemail' => true, 'cancelsub' => false]);
                if (($r['result'] ?? '') !== 'success') {
                    fail('CancelOrder #' . $o['id'] . ': ' . ($r['message'] ?? 'unknown error'));
                }
            }
            $r = api('DeleteOrder', ['orderid' => (int) $o['id']]);
            if (($r['result'] ?? '') !== 'success') {
                fail('DeleteOrder #' . $o['id'] . ': ' . ($r['message'] ?? 'unknown error'));
            }
        }
        $r = api('DeleteClient', ['clientid' => $clientId, 'deleteusers' => true]);
        out(['ok' => ($r['result'] ?? '') === 'success', 'ordersDeleted' => count($orders), 'message' => $r['message'] ?? null]);

    default:
        fail('Unknown command ' . json_encode($a['cmd']));
}
