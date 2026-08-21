<?php
/**
 * Phase 5 harness: drive the coin-group builder over real back-office HTTP.
 *
 * The other phase 5 harness proves the checkout half by calling into the shop.
 * This one proves the half that only exists in a browser: that the panel
 * renders on the module's configuration page, that merchant text arrives
 * escaped, and that the AJAX endpoint behind its buttons refuses a request
 * carrying the wrong page token and accepts one carrying the right one - over
 * the real address, through the real back-office session, past the real
 * firewall.
 *
 * It exists because that guard cannot be exercised any other way. The page
 * token is derived from the employee id and the shop's cookie secret, so there
 * is no employee outside a session to derive it for, and PrestaShop 9 answers
 * the legacy configure address with a redirect to a route of its own - which is
 * exactly the sort of difference between the majors that a source assertion
 * cannot see.
 *
 * IT RESETS THE PASSWORD OF EMPLOYEE 1 and writes coin groups, so it belongs in
 * a disposable cell and nowhere else. It refuses to do anything without the
 * word run as its first argument.
 *
 * KNOWN LIMIT: it signs in on 9.1.4 and on 8.2.7. On 8.0.5 the back office
 * accepts the credentials and then answers the next request with the login page
 * again, so the harness stops there and says so rather than reporting a page it
 * never reached as a panel that failed to render. That cell's builder is
 * checked by hand. What it does still prove there is the half that needs no
 * session: every file parses on the PHP floor, and the checkout side is covered
 * by the other phase 5 harness.
 *
 * Usage inside a cell:  php /tmp/phase5_builder.php run
 *
 * Not part of the shipped module and not run by the suite.
 */

require_once '/var/www/html/config/config.inc.php';

if (!isset($GLOBALS['kernel']) || $GLOBALS['kernel'] === null) {
    $nhpKernelClass = class_exists('FrontKernel') ? 'FrontKernel' : 'AppKernel';
    $nhpKernel = new $nhpKernelClass('dev', true);
    $nhpKernel->boot();
    $GLOBALS['kernel'] = $nhpKernel;
    PrestaShop\PrestaShop\Adapter\SymfonyContainer::resetStaticCache();
}

if (!isset($argv[1]) || $argv[1] !== 'run') {
    echo json_encode(array(
        'ok' => false,
        'why' => 'this harness resets the password of employee 1 and writes coin groups, so it wants the word run',
    )), "\n";
    exit(1);
}

define('NHP_JAR', '/tmp/nhp_admin_cookies.txt');

$email = 'admin@prestashop.com';
$plain = 'NhpProbe!2026';

// Every address is the shop's OWN, and the connection alone is pointed at the
// loopback. A cell publishes its port on the host rather than inside itself, so
// the address PrestaShop builds its links from cannot be dialled from in here -
// and asking for the loopback under its own name instead loses the session on
// the next request, because the back office compares the address it was reached
// at against the one it is configured with, and the session cookie is recorded
// against whichever name the client used.
define('NHP_ORIGIN', 'http://' . (trim((string) Configuration::get('PS_SHOP_DOMAIN')) !== ''
    ? trim((string) Configuration::get('PS_SHOP_DOMAIN'))
    : '127.0.0.1'));

$base = NHP_ORIGIN . '/' . adminDirectory() . '/index.php';

/**
 * The back-office directory, by looking for it.
 *
 * The constant that names it is defined by the back-office front controller
 * and by nothing else, so a script standing in for a browser has to find the
 * directory itself. The installer renames it to a value nobody can guess,
 * which is the point of it, so the only honest answer is the one on disk.
 *
 * @return string
 */
function adminDirectory()
{
    $found = glob(_PS_ROOT_DIR_ . '/admin*', GLOB_ONLYDIR);
    $found = is_array($found) ? $found : array();

    foreach ($found as $path) {
        if (basename($path) === 'admin-api') {
            continue;
        }
        if (is_file($path . '/index.php')) {
            return basename($path);
        }
    }

    return 'admin';
}

/**
 * An address this harness can dial, from an address or a path.
 *
 * @param string $url
 *
 * @return string
 */
function absolute($url)
{
    if (strpos($url, 'http') === 0) {
        return $url;
    }

    return NHP_ORIGIN . (strpos($url, '/') === 0 ? $url : '/' . $url);
}

/**
 * One request, with the session the previous ones built.
 *
 * Redirects are NOT followed. Half of what this harness measures is which
 * address answers what, and a client that quietly followed a redirect would
 * report the answer of a page nobody asked for - which is how the first run of
 * this harness read a PrestaShop 9 redirect page as a builder panel that had
 * failed to render.
 *
 * @param string     $url
 * @param array|null $post
 *
 * @return array
 */
function req($url, $post = null)
{
    $url = absolute($url);
    $parts = parse_url($url);
    $host = isset($parts['host']) ? $parts['host'] : '127.0.0.1';
    $port = isset($parts['port']) ? (int) $parts['port'] : 80;

    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR => NHP_JAR,
        CURLOPT_COOKIEFILE => NHP_JAR,
        CURLOPT_TIMEOUT => 30,
        // The name stays, the socket moves. Everything the shop and the cookie
        // jar compare against is the shop's own address.
        CURLOPT_CONNECT_TO => array($host . ':' . $port . ':127.0.0.1:80'),
    ));
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }

    $out = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return array(
        'code' => $code,
        'headers' => substr($out, 0, $size),
        'body' => substr($out, $size),
    );
}

/**
 * @param array $value
 *
 * @return void
 */
function say(array $value)
{
    echo json_encode($value, JSON_UNESCAPED_SLASHES), "\n";
}

// ---------------------------------------------------------------------------
// A session
// ---------------------------------------------------------------------------

$hashing = new PrestaShop\PrestaShop\Core\Crypto\Hashing();
$employee = new Employee(1);
$employee->passwd = $hashing->hash($plain, _COOKIE_KEY_);
$employee->update();

@unlink(NHP_JAR);

// The two majors do not sign in the same way. PrestaShop 9 posts a Symfony
// form to a route, PrestaShop 8 posts to its own legacy controller, and both
// carry a token that has to be read off the page rather than guessed. The
// fields of both are sent to whichever address the page names, because an extra
// field costs nothing and a missing one is an authentication that silently
// answers with the login page again.
$loginPage = version_compare(_PS_VERSION_, '9.0.0', '<')
    ? $base . '?controller=AdminLogin'
    : $base . '/login';

$page = req($loginPage);
$fields = array();
$inputs = array();
if (preg_match_all('/<input[^>]+>/i', $page['body'], $inputs)) {
    foreach ($inputs[0] as $tag) {
        $name = '';
        $value = '';
        $found = array();
        if (preg_match('/name="([^"]*)"/i', $tag, $found)) {
            $name = $found[1];
        }
        if (preg_match('/value="([^"]*)"/i', $tag, $found)) {
            $value = html_entity_decode($found[1], ENT_QUOTES, 'UTF-8');
        }
        if ($name !== '') {
            $fields[$name] = $value;
        }
    }
}

$action = '';
$form = array();
if (preg_match('/<form[^>]*action="([^"]*login[^"]*)"[^>]*>/i', $page['body'], $form)) {
    $action = html_entity_decode($form[1], ENT_QUOTES, 'UTF-8');
}
$post = version_compare(_PS_VERSION_, '9.0.0', '<')
    ? array(
        'email' => $email,
        'passwd' => $plain,
        'submitLogin' => 1,
        'controller' => 'AdminLogin',
        'redirect' => isset($fields['redirect']) ? $fields['redirect'] : 'AdminDashboard',
        'token' => isset($fields['token']) ? $fields['token'] : '',
        'stay_logged_in' => 1,
    )
    : array(
        'email' => $email,
        'passwd' => $plain,
        '_token' => isset($fields['_token']) ? $fields['_token'] : '',
        'submit_login' => '',
    );

$auth = req($action !== '' ? $action : $loginPage, $post);

$where = '';
$located = array();
if (preg_match('/^Location:[ \t]*([^\r\n]+)/mi', $auth['headers'], $located)) {
    $where = trim($located[1]);
}

// A back office that refused the credentials answers 200 with the form again,
// so the redirect is the only honest signal that a session exists.
$signedIn = $auth['code'] === 302 && strpos($where, 'AdminLogin') === false
    && strpos($where, '/login') === false;

// The session is PROVEN by using it, not by the redirect that followed the
// form. A back office can answer a bad sign-in with a redirect to the page it
// was asked for and then bounce the next request straight back to the login.
if ($signedIn) {
    $proof = req($where);
    $bounced = array();
    $signedIn = $proof['code'] === 200
        || (preg_match('/^Location:[ \t]*([^\r\n]+)/mi', $proof['headers'], $bounced) === 1
            && strpos($bounced[1], 'ogin') === false);
}

say(array(
    'step' => 'sign in',
    'code' => $auth['code'],
    'signed_in' => $signedIn,
    'landed_on' => substr($where, 0, 120),
));

if (!$signedIn) {
    say(array(
        'ok' => false,
        'why' => 'this back office did not hand out a usable session, so nothing below was measured',
    ));
    @unlink(NHP_JAR);
    exit(1);
}

// ---------------------------------------------------------------------------
// The configuration page
// ---------------------------------------------------------------------------

Context::getContext()->employee = new Employee(1);

$first = req($base . '?controller=AdminModules&configure=noholdpay&token=' . Tools::getAdminTokenLite('AdminModules'));

// PrestaShop 9 answers that address with a page whose only content is a meta
// refresh to its own route, and the module's page is served only from the
// second address. PrestaShop 8 serves it outright.
$url = '';
$refresh = array();
if (preg_match("/url='([^']+)'/", $first['body'], $refresh)) {
    $url = html_entity_decode($refresh[1], ENT_QUOTES, 'UTF-8');
} elseif (preg_match('/^Location:[ \t]*([^\r\n]+)/mi', $first['headers'], $refresh)) {
    $url = trim($refresh[1]);
} else {
    $url = $base . '?controller=AdminModules&configure=noholdpay&token='
        . Tools::getAdminTokenLite('AdminModules');
}

$configure = req($url);

$pageToken = '';
$token = array();
if (preg_match('/data-nhp-token="([^"]*)"/', $configure['body'], $token)) {
    $pageToken = $token[1];
}

// A group named with an angle bracket is written first, so the render below is
// measured against merchant text that HAS something to escape.
$idShop = (int) Context::getContext()->shop->id > 0 ? (int) Context::getContext()->shop->id : 1;
$seeded = req($url, array(
    'nhp_action' => 'group_save',
    'nhp_token' => $pageToken,
    'nhp_g_name' => 'Fast <30 min',
    'nhp_g_tokens' => "BTC:BTC\nETH:USDC",
    'nhp_g_default' => 'ETH:USDC',
    'nhp_g_restrict' => '1',
    'nhp_g_enabled' => '1',
));

$rendered = req($url);

say(array(
    'step' => 'the configuration page',
    'url' => substr($url, 0, 140),
    'code' => $configure['code'],
    'builder_rendered' => strpos($rendered['body'], 'id="nhp-groups"') !== false,
    'editor_rendered' => strpos($rendered['body'], 'id="nhp-group-editor"') !== false,
    'script_tag' => strpos($rendered['body'], 'admin-groups.js') !== false,
    'ungrouped_switch' => strpos($rendered['body'], 'NOHOLDPAY_CATCH_ALL') !== false,
    'self_check_row' => strpos($rendered['body'], 'Coin groups') !== false,
    'page_token_length' => strlen($pageToken),
    'seed_answer' => trim(substr($seeded['body'], 0, 120)),
    // The one that matters. Back-office Smarty does not autoescape, so an
    // angle bracket reaching the page unescaped is a stored script in the
    // merchant's own back office.
    'merchant_text_escaped' => strpos($rendered['body'], 'Fast &lt;30 min') !== false,
    'merchant_text_raw' => strpos($rendered['body'], 'Fast <30 min') !== false,
));

// ---------------------------------------------------------------------------
// The endpoint behind the buttons
// ---------------------------------------------------------------------------

$cases = array(
    'the wrong page token' => array(
        'nhp_action' => 'group_save',
        'nhp_token' => 'not-the-token',
        'nhp_g_name' => 'Smuggled',
        'nhp_g_tokens' => 'BTC:BTC',
        'nhp_g_restrict' => '1',
        'nhp_g_enabled' => '1',
    ),
    'no page token at all' => array(
        'nhp_action' => 'group_save',
        'nhp_g_name' => 'Smuggled',
        'nhp_g_tokens' => 'BTC:BTC',
        'nhp_g_restrict' => '1',
        'nhp_g_enabled' => '1',
    ),
    'a group with no coin' => array(
        'nhp_action' => 'group_save',
        'nhp_token' => $pageToken,
        'nhp_g_name' => 'Empty',
        'nhp_g_tokens' => '',
        'nhp_g_restrict' => '1',
        'nhp_g_enabled' => '1',
    ),
    'a coin that is not a coin' => array(
        'nhp_action' => 'group_save',
        'nhp_token' => $pageToken,
        'nhp_g_name' => 'Broken',
        'nhp_g_tokens' => 'not a coin',
        'nhp_g_restrict' => '1',
        'nhp_g_enabled' => '1',
    ),
    'a default coin outside the group' => array(
        'nhp_action' => 'group_save',
        'nhp_token' => $pageToken,
        'nhp_g_name' => 'Mismatched',
        'nhp_g_tokens' => 'BTC:BTC',
        'nhp_g_default' => 'ETH:USDC',
        'nhp_g_restrict' => '1',
        'nhp_g_enabled' => '1',
    ),
    // The unchecked box posts a zero rather than nothing, which is the only way
    // a merchant can turn the restriction off at all.
    'an unrestricted group' => array(
        'nhp_action' => 'group_save',
        'nhp_token' => $pageToken,
        'nhp_g_name' => 'Open group',
        'nhp_g_tokens' => 'BTC:BTC,ETH:USDC',
        'nhp_g_default' => 'ETH:USDC',
        'nhp_g_min' => '5.00',
        'nhp_g_restrict' => '0',
        'nhp_g_enabled' => '1',
    ),
);

foreach ($cases as $label => $post) {
    $answer = req($url, $post);
    say(array('case' => $label, 'answer' => trim(substr($answer['body'], 0, 200))));
}

$rows = Db::getInstance(true)->executeS('SELECT id_group, name, tokens_csv, default_token, min_amount,
    `restrict`, enabled, sort_order FROM ' . _DB_PREFIX_ . 'noholdpay_group WHERE id_shop = ' . $idShop . '
    ORDER BY sort_order ASC', true, false);

say(array('step' => 'what was stored', 'rows' => is_array($rows) ? $rows : array()));

// ---------------------------------------------------------------------------
// Put the shop back
// ---------------------------------------------------------------------------

Db::getInstance(true)->execute('DELETE FROM ' . _DB_PREFIX_ . 'noholdpay_group WHERE id_shop = ' . $idShop);
@unlink(NHP_JAR);

say(array('step' => 'cleaned', 'ok' => true));
