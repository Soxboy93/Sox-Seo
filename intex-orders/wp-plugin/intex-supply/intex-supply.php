<?php
/**
 * Plugin Name: Intex Supply Orders
 * Description: Private ordering page at /supply/order/ with its own login. The first administrator to sign in there owns it and can add salesperson accounts, which see invoices, customers and wholesale prices but never costs. Data is kept in this site's database. Undo: deactivate the plugin.
 * Version: 1.1.0
 * Requires PHP: 7.4
 */

defined( 'ABSPATH' ) || exit;

const INTEX_SUPPLY_SLUG   = 'supply/order';
const INTEX_SUPPLY_PREFIX = 'intex_supply_d_';
const INTEX_SUPPLY_MAX    = 2097152; // bytes per saved document
const INTEX_SUPPLY_AI_DAY = 400;     // Claude calls a day for each salesperson (a scanned page uses 2)

add_action( 'init', 'intex_supply_route', 1 );

/* ---------- who may open the page ---------- */

function intex_supply_owner() {
	return (int) get_option( 'intex_supply_owner', 0 );
}

/** Account ids of the salespeople the owner added. */
function intex_supply_sellers() {
	$l = get_option( 'intex_supply_sellers', array() );
	return is_array( $l ) ? array_values( array_filter( array_map( 'intval', $l ) ) ) : array();
}

/** 'owner', 'seller' or '' (may not open the page). */
function intex_supply_role( $user = null ) {
	$user = $user ? $user : wp_get_current_user();
	if ( ! $user || ! $user->exists() ) {
		return '';
	}
	$owner = intex_supply_owner();
	if ( $owner <= 0 ) {
		return '';
	}
	if ( (int) $user->ID === $owner ) {
		return 'owner';
	}
	return in_array( (int) $user->ID, intex_supply_sellers(), true ) ? 'seller' : '';
}

function intex_supply_allowed( $user = null ) {
	return '' !== intex_supply_role( $user );
}

/** Until the page has an owner, an administrator may take it. */
function intex_supply_can_claim( $user ) {
	return $user && $user->exists() && 0 === intex_supply_owner() && user_can( $user, 'manage_options' );
}

/* ---------- routing ---------- */

function intex_supply_url( $sub = '/' ) {
	return rtrim( (string) get_option( 'home' ), '/' ) . '/' . INTEX_SUPPLY_SLUG . $sub;
}

function intex_supply_route() {
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) parse_url( (string) $_SERVER['REQUEST_URI'], PHP_URL_PATH ) : '';
	$base = rtrim( (string) parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/' );
	if ( '' !== $base && 0 !== strpos( $uri, $base . '/' ) ) {
		return;
	}
	$rel = ltrim( substr( $uri, strlen( $base ) ), '/' );
	if ( INTEX_SUPPLY_SLUG !== $rel && 0 !== strpos( $rel, INTEX_SUPPLY_SLUG . '/' ) ) {
		return;
	}
	$sub    = (string) substr( $rel, strlen( INTEX_SUPPLY_SLUG ) );
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';

	if ( preg_match( '~^/s/([a-z0-9]{1,12}\.webp)$~', $sub, $m ) ) {
		intex_supply_asset( $m[1] );
	}
	if ( ! in_array( $sub, array( '', '/', '/api', '/logout' ), true ) ) {
		return; // not ours: WordPress answers with its normal 404
	}

	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	nocache_headers();
	header( 'X-LiteSpeed-Cache-Control: no-cache' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'X-Frame-Options: DENY' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Referrer-Policy: same-origin' );

	if ( '' === $sub ) {
		wp_redirect( intex_supply_url(), 301 );
		exit;
	}
	if ( '/api' === $sub ) {
		intex_supply_api( $method );
	}
	if ( '/logout' === $sub ) {
		if ( is_user_logged_in() && isset( $_GET['n'] ) && wp_verify_nonce( (string) $_GET['n'], 'intex_supply_out' ) ) {
			wp_logout();
		}
		wp_redirect( intex_supply_url(), 303 );
		exit;
	}
	if ( 'POST' === $method ) {
		intex_supply_post();
	}
	if ( intex_supply_allowed() ) {
		intex_supply_app();
	}
	intex_supply_login_page( '' );
}

function intex_supply_same_origin() {
	if ( empty( $_SERVER['HTTP_ORIGIN'] ) ) {
		return true;
	}
	$o = parse_url( (string) $_SERVER['HTTP_ORIGIN'], PHP_URL_HOST );
	$h = parse_url( (string) get_option( 'home' ), PHP_URL_HOST );
	return $o && $h && strtolower( $o ) === strtolower( $h );
}

/* ---------- photos ---------- */

function intex_supply_asset( $name ) {
	$file = __DIR__ . '/s/' . $name;
	if ( ! is_file( $file ) ) {
		return;
	}
	header( 'Content-Type: image/webp' );
	header( 'Content-Length: ' . filesize( $file ) );
	header( 'Cache-Control: public, max-age=2592000' );
	header( 'X-Content-Type-Options: nosniff' );
	readfile( $file );
	exit;
}

/* ---------- sign in ---------- */

function intex_supply_fail_keys() {
	$ip = isset( $_SERVER['PROXY_REMOTE_ADDR'] ) ? $_SERVER['PROXY_REMOTE_ADDR'] : ( isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '' );
	// The address can be forged on this server, so an overall limit backs up the per-address one.
	return array( 'intex_supply_f_' . md5( (string) $ip ) => 5, 'intex_supply_f_all' => 30 );
}

function intex_supply_locked() {
	foreach ( intex_supply_fail_keys() as $key => $max ) {
		if ( (int) get_transient( $key ) >= $max ) {
			return true;
		}
	}
	return false;
}

function intex_supply_failed() {
	foreach ( intex_supply_fail_keys() as $key => $max ) {
		set_transient( $key, (int) get_transient( $key ) + 1, 15 * MINUTE_IN_SECONDS );
	}
}

function intex_supply_post() {
	if ( ! intex_supply_same_origin() ) {
		intex_supply_login_page( 'Please try again from this page.' );
	}
	$do = isset( $_POST['do'] ) ? (string) $_POST['do'] : '';

	if ( 'claim' === $do ) {
		$user = wp_get_current_user();
		$ok   = isset( $_POST['n'] ) && wp_verify_nonce( (string) $_POST['n'], 'intex_supply_claim' );
		if ( $ok && intex_supply_can_claim( $user ) ) {
			update_option( 'intex_supply_owner', (int) $user->ID, false );
		}
		wp_redirect( intex_supply_url(), 303 );
		exit;
	}

	if ( intex_supply_locked() ) {
		intex_supply_login_page( 'Too many tries. Wait 15 minutes and try again.' );
	}
	$login = isset( $_POST['log'] ) ? trim( (string) wp_unslash( $_POST['log'] ) ) : '';
	$pass  = isset( $_POST['pwd'] ) ? (string) wp_unslash( $_POST['pwd'] ) : '';
	if ( '' === $login || '' === $pass ) {
		intex_supply_login_page( 'Enter your username and password.' );
	}
	$user = wp_authenticate( $login, $pass );
	if ( is_wp_error( $user ) || ! ( intex_supply_allowed( $user ) || intex_supply_can_claim( $user ) ) ) {
		intex_supply_failed();
		intex_supply_login_page( 'Wrong username or password.' );
	}
	if ( intex_supply_can_claim( $user ) ) {
		update_option( 'intex_supply_owner', (int) $user->ID, false );
	}
	wp_set_auth_cookie( $user->ID, true, is_ssl() );
	wp_set_current_user( $user->ID );
	do_action( 'wp_login', $user->user_login, $user );
	wp_redirect( intex_supply_url(), 303 );
	exit;
}

function intex_supply_login_page( $error ) {
	$user  = wp_get_current_user();
	$in    = $user && $user->exists();
	$claim = $in && intex_supply_can_claim( $user );
	$first = 0 === intex_supply_owner();
	status_header( $error ? 403 : 200 );
	header( 'Content-Type: text/html; charset=utf-8' );
	?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Sign in · Intex Supply Orders</title>
<style>
:root{color-scheme:light dark;--bg:light-dark(#f2f6fb,#07111d);--paper:light-dark(#fff,#0e1a2b);--ink:light-dark(#0b1830,#e7eef9);--mute:light-dark(#5a6b85,#93a5bf);--line:light-dark(#c9d6e6,#2a3d59);--band:light-dark(#0a57c6,#0b2c5e);--btn:#0a57c6;--err:light-dark(#b3261e,#ff9d8c)}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;min-height:100dvh;display:grid;grid-template-rows:auto 1fr;background:var(--bg);color:var(--ink);font:16px/1.5 Inter,system-ui,-apple-system,"Segoe UI",sans-serif}
header{background:var(--band);color:#fff;padding:18px max(4vw,16px);font-weight:800;font-size:20px;letter-spacing:-.01em}
main{display:grid;place-items:start center;padding:clamp(24px,8vh,80px) 16px}
form,.card{width:min(380px,100%);background:var(--paper);border:1px solid var(--line);border-radius:14px;padding:26px 24px;display:grid;gap:16px}
h1{font-size:22px;margin:0;letter-spacing:-.01em}
p{margin:0;color:var(--mute);font-size:14px}
label{display:grid;gap:6px;font-weight:600;font-size:14px}
input{font:inherit;padding:12px;border:1px solid var(--line);border-radius:10px;background:var(--bg);color:var(--ink);width:100%;min-height:48px}
input:focus-visible,button:focus-visible{outline:3px solid #13b4c7;outline-offset:2px}
button{font:inherit;font-weight:700;min-height:48px;border:0;border-radius:10px;background:var(--btn);color:#fff;cursor:pointer;padding:0 18px}
.err{color:var(--err);font-weight:600;font-size:14px}
a{color:inherit}
</style>
</head>
<body>
<header>Intex Supply Orders</header>
<main>
<?php if ( $in && ! $claim ) : ?>
<div class="card">
<h1>This page is private</h1>
<p>You are signed in as <?php echo esc_html( $user->display_name ); ?>, and that account cannot open the ordering page.</p>
<p><a href="<?php echo esc_url( wp_logout_url( intex_supply_url() ) ); ?>">Sign out and use another account</a></p>
</div>
<?php elseif ( $claim ) : ?>
<form method="post" action="<?php echo esc_url( intex_supply_url() ); ?>">
<h1>Make this page yours</h1>
<p>You are signed in as <?php echo esc_html( $user->display_name ); ?>. After this, only your account can open the ordering page.</p>
<input type="hidden" name="do" value="claim">
<input type="hidden" name="n" value="<?php echo esc_attr( wp_create_nonce( 'intex_supply_claim' ) ); ?>">
<button>Lock it to my account</button>
</form>
<?php else : ?>
<form method="post" action="<?php echo esc_url( intex_supply_url() ); ?>" autocomplete="on">
<h1>Sign in</h1>
<?php if ( $error ) : ?><div class="err" role="alert"><?php echo esc_html( $error ); ?></div><?php endif; ?>
<?php if ( $first ) : ?><p>Use your website administrator account. The first sign-in locks this page to that account.</p><?php endif; ?>
<label>Username or email<input name="log" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus></label>
<label>Password<input name="pwd" type="password" autocomplete="current-password" required></label>
<button>Sign in</button>
</form>
<?php endif; ?>
</main>
</body>
</html><?php
	exit;
}

/* ---------- the ordering page ---------- */

function intex_supply_app() {
	$html = @file_get_contents( __DIR__ . '/app.html' );
	$shim = @file_get_contents( __DIR__ . '/shim.js' );
	if ( ! $html || ! $shim ) {
		status_header( 500 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'The ordering page files are missing from the plugin folder.';
		exit;
	}
	$user = wp_get_current_user();
	$role = intex_supply_role( $user );
	$cfg  = array(
		'api'    => intex_supply_url( '/api' ),
		'logout' => intex_supply_url( '/logout' ) . '?n=' . wp_create_nonce( 'intex_supply_out' ),
		'who'    => $user->display_name,
		'role'   => $role,
		'ai'     => '' !== intex_supply_ai_key(),
	);
	// On the website Claude is reached with the owner's own key, set in the Settings tab.
	$html = str_replace( 'Open the page on claude.ai while signed in.', 'Add your Claude key in the Settings tab to use this.', $html );
	if ( 'owner' !== $role ) {
		// The page's own text about the owner's discount and markup is not sent to a salesperson.
		$html = preg_replace( array( '~/\*own\*/.*?/\*/own\*/~s', '~<!--own-->.*?<!--/own-->~s' ), array( '0', '' ), $html );
	}
	$head = '<meta name="robots" content="noindex,nofollow"><script>window.__INTEX_SUPPLY='
		. json_encode( $cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';' . $shim . '</script>';
	$pos  = stripos( $html, '<head>' );
	$html = false === $pos ? $head . $html : substr( $html, 0, $pos + 6 ) . $head . substr( $html, $pos + 6 );
	status_header( 200 );
	header( 'Content-Type: text/html; charset=utf-8' );
	echo $html; // phpcs:ignore -- the page's own HTML file
	exit;
}

/* ---------- data ---------- */

function intex_supply_json( $body, $code = 200 ) {
	status_header( $code );
	header( 'Content-Type: application/json; charset=utf-8' );
	echo is_string( $body ) ? $body : json_encode( $body );
	exit;
}

function intex_supply_key( $path ) {
	return INTEX_SUPPLY_PREFIX . str_replace( '/', '__', $path );
}

function intex_supply_valid_path( $path ) {
	return is_string( $path ) && 1 === preg_match( '~^[A-Za-z0-9-]{1,32}/[A-Za-z0-9-]{1,100}$~', $path );
}

function intex_supply_rev() {
	return (int) get_option( 'intex_supply_rev', 0 );
}

function intex_supply_encode( $data ) {
	// Non-English letters are stored as \uXXXX codes so they survive any database character set.
	return json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
}

/** Deep merge: objects merge key by key; everything else (numbers, text, lists, null) replaces. */
function intex_supply_merge( $a, $b ) {
	foreach ( get_object_vars( $b ) as $k => $v ) {
		$k = (string) $k;
		if ( $v instanceof stdClass ) {
			$cur    = isset( $a->$k ) && $a->$k instanceof stdClass ? $a->$k : new stdClass();
			$a->$k = intex_supply_merge( $cur, $v );
		} else {
			$a->$k = $v;
		}
	}
	return $a;
}

/**
 * What a salesperson may see of one document: customers, invoices, wholesale prices and what the scanner
 * learned as they are; price lists and seasons without any price; nothing at all of the rest.
 */
function intex_supply_seller_doc( $path, $json ) {
	$c = substr( $path, 0, (int) strpos( $path, '/' ) );
	if ( 'learn/main' === $path || in_array( $c, array( 'customers', 'invoices', 'wholesale' ), true ) ) {
		return $json;
	}
	$pick = function ( $o, $keys ) {
		$r = new stdClass();
		foreach ( $keys as $k ) {
			if ( $o instanceof stdClass && isset( $o->$k ) && is_scalar( $o->$k ) ) {
				$r->$k = $o->$k;
			}
		}
		return $r;
	};
	if ( 'app/settings' !== $path && 'seasons' !== $c && 'pricelists' !== $c ) {
		return null;
	}
	$d = json_decode( $json );
	if ( 'app/settings' === $path ) {
		return intex_supply_encode( $pick( $d, array( 'currency', 'sell' ) ) );
	}
	if ( 'seasons' === $c ) {
		return intex_supply_encode( $pick( $d, array( 'name', 'status', 'created' ) ) );
	}
	$out        = new stdClass();
	$out->items = new stdClass();
	if ( $d instanceof stdClass && isset( $d->items ) && $d->items instanceof stdClass ) {
		foreach ( get_object_vars( $d->items ) as $k => $i ) {
			$k              = (string) $k;
			$out->items->$k = $pick( $i, array( 'name', 'size', 'cat', 'ctn', 'pos' ) );
		}
	}
	return intex_supply_encode( $out );
}

/** Why a salesperson may not make this write, or '' when it is allowed. */
function intex_supply_seller_denied( $op, $path ) {
	if ( ! is_string( $path ) || ! intex_supply_valid_path( $path ) ) {
		return 'path';
	}
	list( $c, $id ) = explode( '/', $path );
	if ( 'learn/main' === $path || 'invoices' === $c ) {
		return 'delete' === $op ? 'owner_only' : '';
	}
	if ( 'customers' !== $c ) {
		return 'owner_only';
	}
	if ( 'delete' === $op ) {
		foreach ( get_object_vars( json_decode( intex_supply_all() ) ) as $p => $d ) {
			if ( 0 === strpos( $p, 'invoices/' ) && isset( $d->cust ) && $d->cust === $id ) {
				return 'has_invoices';
			}
		}
	}
	return '';
}

function intex_supply_all( $seller = false ) {
	global $wpdb;
	$rows = $wpdb->get_results(
		$wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( INTEX_SUPPLY_PREFIX ) . '%' )
	);
	$out = array();
	foreach ( (array) $rows as $r ) {
		$path = str_replace( '__', '/', substr( $r->option_name, strlen( INTEX_SUPPLY_PREFIX ) ) );
		if ( intex_supply_valid_path( $path ) && '' !== (string) $r->option_value ) {
			$val = $seller ? intex_supply_seller_doc( $path, $r->option_value ) : $r->option_value;
			if ( null !== $val && false !== $val ) {
				$out[] = json_encode( $path ) . ':' . $val;
			}
		}
	}
	return '{' . implode( ',', $out ) . '}';
}

/** One write. Returns array( http code, array body ). */
function intex_supply_write( $op, $path, $data ) {
	if ( ! intex_supply_valid_path( $path ) ) {
		return array( 400, array( 'error' => 'path' ) );
	}
	$key = intex_supply_key( $path );
	if ( 'delete' === $op ) {
		delete_option( $key );
	} elseif ( 'set' === $op || 'update' === $op ) {
		if ( ! $data instanceof stdClass ) {
			return array( 400, array( 'error' => 'data' ) );
		}
		if ( 'update' === $op ) {
			$old = get_option( $key, '' );
			$old = is_string( $old ) && '' !== $old ? json_decode( $old ) : null;
			if ( ! $old instanceof stdClass ) {
				return array( 404, array( 'error' => 'missing' ) );
			}
			$data = intex_supply_merge( $old, $data );
		}
		$json = intex_supply_encode( $data );
		if ( false === $json || strlen( $json ) > INTEX_SUPPLY_MAX ) {
			return array( 413, array( 'error' => 'size' ) );
		}
		update_option( $key, $json, false );
		if ( get_option( $key, '' ) !== $json ) {
			return array( 500, array( 'error' => 'save' ) );
		}
	} else {
		return array( 400, array( 'error' => 'op' ) );
	}
	$rev = intex_supply_rev() + 1;
	update_option( 'intex_supply_rev', $rev, false );
	return array( 200, array( 'rev' => $rev ) );
}

function intex_supply_api( $method ) {
	$role = intex_supply_role();
	if ( '' === $role ) {
		intex_supply_json( array( 'error' => 'auth' ), 401 );
	}
	// A custom header cannot be sent by another website's page, which blocks forged requests.
	if ( ! isset( $_SERVER['HTTP_X_INTEX_SUPPLY'] ) || '1' !== $_SERVER['HTTP_X_INTEX_SUPPLY'] || ! intex_supply_same_origin() ) {
		intex_supply_json( array( 'error' => 'origin' ), 403 );
	}
	if ( 'GET' === $method ) {
		$rev = intex_supply_rev();
		if ( isset( $_GET['rev'] ) && (string) $rev === (string) $_GET['rev'] ) {
			intex_supply_json( array( 'rev' => $rev ) );
		}
		intex_supply_json( '{"rev":' . $rev . ',"docs":' . intex_supply_all( 'owner' !== $role ) . '}' );
	}
	if ( 'POST' !== $method ) {
		intex_supply_json( array( 'error' => 'method' ), 405 );
	}
	$raw  = apply_filters( 'intex_supply_raw_body', null );
	$raw  = is_string( $raw ) ? $raw : file_get_contents( 'php://input' );
	$body = json_decode( (string) $raw );
	$act  = isset( $_GET['a'] ) ? (string) $_GET['a'] : '';
	if ( 'owner' !== $role && ( 'key' === $act || 'sellers' === $act ) ) {
		intex_supply_json( array( 'error' => 'owner_only' ), 409 );
	}
	if ( 'sellers' === $act ) {
		intex_supply_sellers_api( $body );
	}
	if ( 'key' === $act ) {
		intex_supply_save_key( $body );
	}
	if ( 'ai' === $act ) {
		if ( 'owner' !== $role ) {
			// Scans are billed to the owner's key: a day's limit for each salesperson.
			$day = 'intex_supply_ai_' . get_current_user_id() . '_' . gmdate( 'Ymd' );
			$n   = (int) get_transient( $day );
			if ( $n >= INTEX_SUPPLY_AI_DAY ) {
				intex_supply_json( array( 'error' => 'rate_limited' ), 429 );
			}
			set_transient( $day, $n + 1, DAY_IN_SECONDS );
		}
		intex_supply_ai( $body );
	}
	if ( ! $body instanceof stdClass || ! isset( $body->op, $body->path ) ) {
		intex_supply_json( array( 'error' => 'body' ), 400 );
	}
	if ( 'owner' !== $role ) {
		$no = intex_supply_seller_denied( (string) $body->op, $body->path );
		if ( '' !== $no ) {
			intex_supply_json( array( 'error' => $no ), 409 );
		}
		// Who first saved an invoice is recorded by the site, not by the browser.
		if ( 0 === strpos( $body->path, 'invoices/' ) && isset( $body->data ) && $body->data instanceof stdClass ) {
			$old            = json_decode( (string) get_option( intex_supply_key( $body->path ), '' ) );
			$body->data->by = $old instanceof stdClass ? ( isset( $old->by ) ? $old->by : '' ) : wp_get_current_user()->display_name;
		}
	}
	list( $code, $res ) = intex_supply_write( (string) $body->op, $body->path, isset( $body->data ) ? $body->data : null );
	if ( 200 === $code && 'delete' !== $body->op ) {
		intex_supply_json( '{"rev":' . (int) $res['rev'] . ',"data":' . get_option( intex_supply_key( $body->path ), 'null' ) . '}' );
	}
	intex_supply_json( $res, $code );
}

/* ---------- salespeople ---------- */

/** Owner only: list, add or remove salesperson accounts. Answers with the current list. */
function intex_supply_sellers_api( $body ) {
	$list = intex_supply_sellers();
	$do   = $body instanceof stdClass && isset( $body->do ) ? (string) $body->do : 'list';
	$str  = function ( $k ) use ( $body ) {
		return isset( $body->$k ) && is_string( $body->$k ) ? trim( $body->$k ) : '';
	};
	if ( 'add' === $do ) {
		$login = $str( 'login' );
		$name  = $str( 'name' );
		$pass  = isset( $body->pass ) && is_string( $body->pass ) ? $body->pass : '';
		if ( '' === $name || ! preg_match( '~^[A-Za-z0-9._-]{3,40}$~', $login ) ) {
			intex_supply_json( array( 'error' => 'login' ), 400 );
		}
		if ( strlen( $pass ) < 8 ) {
			intex_supply_json( array( 'error' => 'short' ), 400 );
		}
		// Only a brand new account: an existing one is never taken over or given a new password.
		if ( username_exists( $login ) ) {
			intex_supply_json( array( 'error' => 'taken' ), 400 );
		}
		$id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_pass'    => $pass,
				'display_name' => sanitize_text_field( $name ),
				'role'         => 'subscriber',
			)
		);
		if ( is_wp_error( $id ) ) {
			intex_supply_json( array( 'error' => 'failed' ), 400 );
		}
		update_user_meta( (int) $id, 'intex_supply_seller', 1 );
		$list[] = (int) $id;
		update_option( 'intex_supply_sellers', $list, false );
	} elseif ( 'pass' === $do || 'remove' === $do ) {
		$id = isset( $body->id ) ? (int) $body->id : 0;
		if ( ! in_array( $id, $list, true ) || ! get_user_meta( $id, 'intex_supply_seller', true ) ) {
			intex_supply_json( array( 'error' => 'unknown' ), 400 );
		}
		if ( 'remove' === $do ) {
			$list = array_values( array_diff( $list, array( $id ) ) );
			update_option( 'intex_supply_sellers', $list, false );
		} else {
			$pass = isset( $body->pass ) && is_string( $body->pass ) ? $body->pass : '';
			if ( strlen( $pass ) < 8 ) {
				intex_supply_json( array( 'error' => 'short' ), 400 );
			}
			wp_set_password( $pass, $id );
		}
		WP_Session_Tokens::get_instance( $id )->destroy_all();
	}
	$out = array();
	foreach ( $list as $id ) {
		$u = get_userdata( $id );
		if ( $u ) {
			$out[] = array( 'id' => $id, 'login' => $u->user_login, 'name' => $u->display_name );
		}
	}
	intex_supply_json( array( 'sellers' => $out ) );
}

/* ---------- Claude (scanners and typed instructions) ---------- */

function intex_supply_ai_key() {
	$k = get_option( 'intex_supply_ai_key', '' );
	return is_string( $k ) ? $k : '';
}

/** Save or clear the owner's Claude API key. The key is never sent back to the browser. */
function intex_supply_save_key( $body ) {
	$key = $body instanceof stdClass && isset( $body->key ) && is_string( $body->key ) ? trim( $body->key ) : null;
	if ( null === $key ) {
		intex_supply_json( array( 'error' => 'body' ), 400 );
	}
	if ( '' === $key ) {
		delete_option( 'intex_supply_ai_key' );
		intex_supply_json( array( 'ai' => false ) );
	}
	if ( ! preg_match( '~^sk-ant-[A-Za-z0-9_-]{20,300}$~', $key ) ) {
		intex_supply_json( array( 'error' => 'format' ), 400 );
	}
	update_option( 'intex_supply_ai_key', $key, false );
	intex_supply_json( array( 'ai' => true ) );
}

/** One question to Claude: text plus optional photos in, Claude's text out. */
function intex_supply_ai( $body ) {
	$key = intex_supply_ai_key();
	if ( '' === $key ) {
		intex_supply_json( array( 'error' => 'no_key' ), 409 );
	}
	if ( ! $body instanceof stdClass || ! isset( $body->prompt ) || ! is_string( $body->prompt ) || '' === $body->prompt ) {
		intex_supply_json( array( 'error' => 'body' ), 400 );
	}
	$content = array();
	$images  = isset( $body->images ) && is_array( $body->images ) ? $body->images : array();
	if ( count( $images ) > 6 ) {
		intex_supply_json( array( 'error' => 'images' ), 400 );
	}
	foreach ( $images as $img ) {
		$type = $img instanceof stdClass && isset( $img->type ) ? (string) $img->type : '';
		$data = $img instanceof stdClass && isset( $img->data ) ? (string) $img->data : '';
		if ( ! in_array( $type, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) || '' === $data || ! preg_match( '~^[A-Za-z0-9+/]+=*$~', $data ) ) {
			intex_supply_json( array( 'error' => 'images' ), 400 );
		}
		$content[] = array(
			'type'   => 'image',
			'source' => array( 'type' => 'base64', 'media_type' => $type, 'data' => $data ),
		);
	}
	$content[] = array( 'type' => 'text', 'text' => $body->prompt );
	$request   = array(
		'model'         => 'claude-opus-5-5',
		'max_tokens'    => 16000,
		'output_config' => array( 'effort' => isset( $body->tier ) && 'complex' === $body->tier ? 'high' : 'medium' ),
		'fallbacks'     => 'default',
		'messages'      => array( array( 'role' => 'user', 'content' => $content ) ),
	);
	if ( function_exists( 'set_time_limit' ) ) {
		@set_time_limit( 200 );
	}
	// Reading a photo can take over a minute; the site sits behind Cloudflare, which gives up on a
	// silent connection after 100 seconds. Send a first byte now so it keeps waiting.
	status_header( 200 );
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'X-Accel-Buffering: no' );
	while ( ob_get_level() > 0 ) {
		@ob_end_flush();
	}
	echo ' ';
	flush();
	$out = function ( $a ) {
		echo json_encode( $a );
		exit;
	};
	$res = wp_remote_post(
		'https://api.anthropic.com/v1/messages',
		array(
			'timeout' => 170,
			'headers' => array(
				'Content-Type'      => 'application/json',
				'x-api-key'         => $key,
				'anthropic-version' => '2026-10-21',
				'anthropic-beta'    => 'server-side-fallback-2026-07-01',
			),
			'body'    => json_encode( $request ),
		)
	);
	if ( is_wp_error( $res ) ) {
		$out( array( 'error' => 'unreachable' ) );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$json = json_decode( (string) wp_remote_retrieve_body( $res ) );
	if ( 401 === $code || 403 === $code ) {
		$out( array( 'error' => 'bad_key' ) );
	}
	if ( 429 === $code || 529 === $code ) {
		$out( array( 'error' => 'rate_limited' ) );
	}
	if ( 200 !== $code || ! $json instanceof stdClass || ! isset( $json->content ) || ! is_array( $json->content ) ) {
		$why = $json instanceof stdClass && isset( $json->error->message ) ? substr( (string) $json->error->message, 0, 200 ) : '';
		$out( array( 'error' => 'claude', 'status' => $code, 'message' => $why ) );
	}
	if ( isset( $json->stop_reason ) && 'refusal' === $json->stop_reason ) {
		$out( array( 'error' => 'refused' ) );
	}
	$text = '';
	foreach ( $json->content as $block ) {
		if ( $block instanceof stdClass && isset( $block->type, $block->text ) && 'text' === $block->type ) {
			$text .= $block->text;
		}
	}
	$out(
		array(
			'text'      => $text,
			'truncated' => isset( $json->stop_reason ) && 'max_tokens' === $json->stop_reason,
		)
	);
}

/**
 * Load a backup file made of {"docs":{"collection/id":{...}}} into the site.
 * Used once from the command line to bring the data over; not reachable from the web.
 */
function intex_supply_import_file( $file ) {
	$j = json_decode( (string) file_get_contents( $file ) );
	if ( ! $j instanceof stdClass || ! isset( $j->docs ) || ! $j->docs instanceof stdClass ) {
		return 'Not a backup file.';
	}
	$n = 0;
	foreach ( get_object_vars( $j->docs ) as $path => $data ) {
		list( $code ) = intex_supply_write( 'set', (string) $path, $data );
		if ( 200 !== $code ) {
			return "Stopped at $path (code $code) after $n documents.";
		}
		$n++;
	}
	return "Imported $n documents.";
}
