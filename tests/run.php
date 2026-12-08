<?php
// Tests du SDK PHP : sans réseau, puis bac à sable si PAYWALLEX_TEST_KEY est défini. php tests/run.php. Signé : Superagent.
declare(strict_types=1);
spl_autoload_register(static function (string $c): void { $f = __DIR__ . '/../src/' . substr(strrchr('\\' . $c, '\\'), 1) . '.php'; if (is_file($f)) require $f; });
use Paywallex\{Paywallex, PaywallexException, Webhook};

$pass = 0; $fail = 0; $skip = 0;
function check(string $name, callable $fn): void {
    global $pass, $fail, $skip;
    try { $r = $fn(); if ($r === 'skip') { $skip++; echo "- $name (sauté)\n"; return; } $pass++; echo "ok $name\n"; }
    catch (\Throwable $e) { $fail++; echo "ÉCHEC $name : " . $e->getMessage() . "\n"; }
}
function eq($a, $b, string $m = ''): void { if ($a !== $b) throw new \Exception("$m attendu " . var_export($b, true) . ', obtenu ' . var_export($a, true)); }
function throwsCode(callable $fn, string $code): PaywallexException { try { $fn(); } catch (PaywallexException $e) { eq($e->errorCode, $code); return $e; } throw new \Exception("pas d'erreur $code"); }
$sign = static fn (string $b, string $s, ?int $t = null) => 't=' . ($t ??= time()) . ',v1=' . hash_hmac('sha256', "$t.$b", $s);

check('webhook : valide, invalide, expirée, absente', function () use ($sign) {
    $b = json_encode(['id' => 'evt_1', 'type' => 'payment.succeeded']);
    eq(Webhook::constructEvent($b, $sign($b, 'k'), 'k')['type'], 'payment.succeeded');
    throwsCode(fn () => Webhook::constructEvent($b, $sign($b, 'autre'), 'k'), 'invalid_signature');
    throwsCode(fn () => Webhook::constructEvent($b, $sign($b, 'k', 1000), 'k'), 'signature_expired');
    throwsCode(fn () => Webhook::constructEvent($b, null, 'k'), 'invalid_signature');
});
check('POST : nouvelle tentative après 503, même clé d\'idempotence', function () {
    $keys = []; $n = 0;
    $t = function ($m, $u, $h, $b) use (&$keys, &$n) { $keys[] = $h['Idempotency-Key']; $n++;
        return $n === 1 ? [503, [], '{}'] : [201, [], json_encode(['id' => 'cs_1', 'url' => 'u', 'amount' => 1000])]; };
    $p = new Paywallex('pwx_sk_test_x', ['transport' => $t]);
    eq($p->checkoutSessions->create(['currency' => 'XOF', 'amount' => 1000])['id'], 'cs_1'); eq($n, 2); eq($keys[0], $keys[1]);
});
check('erreur /v1 : code, param, request_id', function () {
    $t = fn () => [400, [], json_encode(['error' => ['code' => 'parameter_invalid', 'message' => 'Invalid parameter: amount.', 'param' => 'amount', 'request_id' => 'req_1']])];
    $e = throwsCode(fn () => (new Paywallex('k', ['transport' => $t]))->refunds->create(['payment' => 'x']), 'parameter_invalid');
    eq($e->param, 'amount'); eq($e->requestId, 'req_1'); eq($e->status, 400);
});
check('clé obligatoire, en-têtes, adresse', function () {
    throwsCode(fn () => new Paywallex(''), 'configuration_error');
    $seen = null; $t = function ($m, $u, $h) use (&$seen) { $seen = [$m, $u, $h]; return [200, [], '{"object":"network_status","data":[]}']; };
    (new Paywallex('pwx_sk_test_x', ['transport' => $t, 'base_url' => 'https://api.paywallex.app/', 'language' => 'en']))->networkStatus();
    eq($seen[1], 'https://api.paywallex.app/v1/network_status'); eq($seen[2]['Authorization'], 'Bearer pwx_sk_test_x'); eq($seen[2]['Accept-Language'], 'en');
    eq(isset($seen[2]['Idempotency-Key']), false);
});
check('pagination : suit starting_after', function () {
    $urls = []; $t = function ($m, $u) use (&$urls) { $urls[] = $u;
        return [200, [], json_encode(str_contains($u, 'starting_after=p2') ? ['data' => [['id' => 'p3']], 'has_more' => false] : ['data' => [['id' => 'p1'], ['id' => 'p2']], 'has_more' => true])]; };
    $ids = []; foreach ((new Paywallex('k', ['transport' => $t]))->payments->all(['limit' => 2]) as $x) $ids[] = $x['id'];
    eq($ids, ['p1', 'p2', 'p3']); eq(count($urls), 2);
});
check('action inconnue refusée', function () { throwsCode(fn () => (new Paywallex('k'))->invoices->action('x', 'delete'), 'configuration_error'); });

$key = getenv('PAYWALLEX_TEST_KEY') ?: null; $base = getenv('PAYWALLEX_BASE_URL') ?: 'https://api.paywallex.app';
check('bac à sable : réseaux, compte, pagination, erreurs', function () use ($key, $base) {
    if (!$key) return 'skip';
    $p = new Paywallex($key, ['base_url' => $base]);
    eq($p->networkStatus()['object'], 'network_status'); eq(is_string($p->account()['id'] ?? null), true);
    $n = 0; foreach ($p->payments->all(['limit' => 2]) as $_) { if (++$n >= 3) break; }
    $e = throwsCode(fn () => $p->checkoutSessions->create(['currency' => 'XOF', 'amount' => 1000, 'line_items' => [['name' => 'x', 'unit_amount' => 500]]]), 'amount_mismatch');
    eq($e->param, 'amount');
    throwsCode(fn () => $p->disputes->retrieve('00000000-0000-4000-8000-000000000000'), 'resource_missing');
    $en = throwsCode(fn () => (new Paywallex($key, ['base_url' => $base, 'language' => 'en']))->disputes->retrieve('x'), 'resource_missing');
    eq($en->getMessage(), 'No such resource.');
});
check('bac à sable : session avec panier (compte non démo)', function () use ($key, $base) {
    if (!$key) return 'skip';
    try { $s = (new Paywallex($key, ['base_url' => $base]))->checkoutSessions->create(['currency' => 'XOF', 'line_items' => [['name' => 'Garba', 'unit_amount' => 1500, 'quantity' => 2]]]); }
    catch (PaywallexException $e) { if ($e->errorCode === 'review_demo_blocked') return 'skip'; throw $e; }
    eq($s['amount'], 3000);
});
check('DV7 : Elements et usage aux bonnes adresses', function () {
    $seen = []; $t = function ($m, $u, $h, $b) use (&$seen) { $seen[] = [$m, $u, $b]; return [200, [], '{"id":"es_1","object":"element_session","client_secret":"pwx_es_x"}']; };
    $px = new Paywallex('pwx_sk_test_x', ['transport' => $t, 'base_url' => 'https://api.paywallex.app']);
    eq($px->elementSessions->create(['mode' => 'subscription', 'plan' => 'c332106f-e94b-4c73-bde5-68d01f0018da'])['client_secret'], 'pwx_es_x');
    $px->elementSessions->retrieve('es_1'); $px->elementSessions->action('es_1', 'cancel');
    $px->reportUsage('sub_1', 3, 'Images'); $px->usage('sub_1', ['limit' => 5]);
    eq(array_map(fn ($x) => $x[0] . ' ' . $x[1], $seen), ['POST https://api.paywallex.app/v1/elements/sessions', 'GET https://api.paywallex.app/v1/elements/sessions/es_1',
        'POST https://api.paywallex.app/v1/elements/sessions/es_1/cancel', 'POST https://api.paywallex.app/v1/subscriptions/sub_1/usage', 'GET https://api.paywallex.app/v1/subscriptions/sub_1/usage?limit=5']);
    eq(json_decode((string) $seen[3][2], true), ['quantity' => 3, 'description' => 'Images']);
});
check('2.0.0 : retraits, liens de boutique, fichiers aux bonnes adresses', function () {
    $seen = []; $t = function ($m, $u, $h, $b) use (&$seen) { $seen[] = [$m, $u, $b]; return str_ends_with($u, '/pdf') || str_ends_with($u, '/receipt') ? [200, [], '%PDF-1.7'] : [200, [], '{"object":"list","data":[]}']; };
    $px = new Paywallex('pwx_sk_test_x', ['transport' => $t, 'base_url' => 'https://api.paywallex.app']);
    $px->wallets->list(); $px->payouts->create(['wallet' => '7f1e1f0e-0000-4000-8000-000000000001', 'amount' => 5000, 'currency' => 'XOF']);
    $px->products->list(); $px->checkoutLinks->create(['title' => 'CMD-1', 'amount' => 1000, 'currency' => 'XOF', 'reference' => 'CMD-1']);
    $px->checkoutLinkByReference('CMD 1');
    eq($px->invoicePdf('inv_1'), '%PDF-1.7'); eq($px->paymentReceiptPdf('pay_1'), '%PDF-1.7'); $px->statementCsv('st_1');
    eq(array_map(fn ($x) => $x[0] . ' ' . $x[1], $seen), ['GET https://api.paywallex.app/v1/wallets', 'POST https://api.paywallex.app/v1/payouts',
        'GET https://api.paywallex.app/v1/products', 'POST https://api.paywallex.app/v1/checkout_links', 'GET https://api.paywallex.app/v1/checkout_links/by_reference/CMD%201',
        'GET https://api.paywallex.app/v1/invoices/inv_1/pdf', 'GET https://api.paywallex.app/v1/payments/pay_1/receipt', 'GET https://api.paywallex.app/v1/statements/st_1/csv']);
    $ko = false; try { $px->customers; } catch (PaywallexException $e) { $ko = $e->getMessage() === 'Objet inconnu : customers.'; } eq($ko, true);
});
check('2.1.0 : webhook de l\'application (audit MCP)', function () {
    $seen = []; $t = function ($m, $u, $h, $b) use (&$seen) { $seen[] = $m . ' ' . $u; return [200, [], '{"object":"app_webhook"}']; };
    $px = new Paywallex('pwx_sk_test_x', ['transport' => $t, 'base_url' => 'https://api.paywallex.app']);
    $px->appWebhook(); $px->setAppWebhook(['url' => 'https://exemple.ci/hook']); $px->rotateAppWebhookSecret();
    eq($seen, ['GET https://api.paywallex.app/v1/app/webhook', 'POST https://api.paywallex.app/v1/app/webhook', 'POST https://api.paywallex.app/v1/app/webhook/rotate_secret']);
});
check('2.2.0 : rattacher un vendeur et lister ses vendeurs (/v1/split_sellers)', function () {
    $seen = []; $t = function ($m, $u, $h, $b) use (&$seen) { $seen[] = [$m . ' ' . $u, $b];
        return $m === 'POST' ? [201, [], '{"object":"split_seller","destination":"@fatoucouture","status":"pending"}']
            : [200, [], '{"object":"list","data":[{"object":"split_seller","destination":"@fatoucouture","status":"accepted"}]}']; };
    $px = new Paywallex('pwx_sk_test_x', ['transport' => $t, 'base_url' => 'https://api.paywallex.app']);
    eq($px->splitSellers->create(['destination' => '@fatoucouture'])['status'], 'pending');
    eq($px->splitSellers->list()['data'][0]['status'], 'accepted');
    eq(array_column($seen, 0), ['POST https://api.paywallex.app/v1/split_sellers', 'GET https://api.paywallex.app/v1/split_sellers']);
    eq(json_decode($seen[0][1], true), ['destination' => '@fatoucouture']);
});
echo "\n$pass réussis, $fail échoués, $skip sautés\n";
exit($fail ? 1 : 0);
