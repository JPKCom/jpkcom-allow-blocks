<?php
/**
 * Regression tests for saving the block matrix.
 *
 * Runs standalone. Renders the real settings screen, collects what a browser
 * would submit for it, cuts it at PHP's max_input_vars where a case asks for
 * that, and fires the registered admin_post handler. Every case compares the
 * stored permissions, because a missing checkbox reads as "blocked": an
 * incomplete form must not change them.
 *
 * @package JPKCom_Allow_Blocks
 * @since 3.2.0
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

/** Thrown instead of leaving the process on a redirect. */
class Redirected extends Exception {}

$GLOBALS['hooks']   = array();
$GLOBALS['options'] = array();
$GLOBALS['site_roles']   = array();
$GLOBALS['blocks']  = array();

class WP_Block_Type_Registry {
    public static function get_instance(): self {
        return new self();
    }
    public function get_all_registered(): array {
        return array_combine( $GLOBALS['blocks'], array_map( static fn( $name ) => (object) array( 'title' => $name, 'category' => 'text' ), $GLOBALS['blocks'] ) );
    }
}

function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void {
    $GLOBALS['hooks'][ $hook ] = $callback;
}
function get_option( string $name, mixed $default_value = false ): mixed {
    return $GLOBALS['options'][ $name ] ?? $default_value;
}
function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
    $GLOBALS['options'][ $name ] = $value;
    return true;
}
function wp_roles(): object {
    return (object) array( 'roles' => $GLOBALS['site_roles'] );
}
function current_user_can( string $cap ): bool {
    return true;
}
function check_admin_referer( string $action, string $name ): void {}
function wp_unslash( mixed $value ): mixed {
    return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}
function slash( mixed $value ): mixed {
    return is_array( $value ) ? array_map( 'slash', $value ) : addslashes( (string) $value );
}
function sanitize_key( string $key ): string {
    return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', $key ) );
}
function sanitize_text_field( mixed $text ): string {
    return is_string( $text ) ? trim( strip_tags( $text ) ) : '';
}
function current_time( string $type ): string {
    return 'now';
}
function __( string $text, string $domain = '' ): string {
    return $text;
}
function esc_html__( string $text, string $domain = '' ): string {
    return $text;
}
function esc_attr__( string $text, string $domain = '' ): string {
    return $text;
}
function esc_html( mixed $text ): string {
    return htmlspecialchars( (string) $text );
}
function esc_attr( mixed $text ): string {
    return htmlspecialchars( (string) $text );
}
function esc_url( string $url ): string {
    return $url;
}
function absint( mixed $value ): int {
    return abs( (int) $value );
}
function checked( mixed $checked ): void {
    echo $checked ? ' checked="checked"' : '';
}
function wp_nonce_field( string $action, string $name ): void {
    echo '<input type="hidden" name="' . $name . '" value="nonce" />';
}
function submit_button( string $text, string $type, string $name ): void {
    echo '<input type="submit" name="' . $name . '" value="' . $text . '" />';
}
function admin_url( string $path ): string {
    return $path;
}
function add_query_arg( string $key, string $value, string $url ): string {
    return $url . '&' . $key . '=' . $value;
}
function wp_safe_redirect( string $url ): void {
    throw new Redirected( $url );
}

require dirname( __DIR__ ) . '/includes/settings-store.php';
require dirname( __DIR__ ) . '/includes/admin-page.php';

$passed = 0;
$failed = 0;

function check( string $name, mixed $actual, mixed $expected ): void {
    global $passed, $failed;

    if ( $actual === $expected ) {
        ++$passed;
        echo "  ok   {$name}\n";
        return;
    }

    ++$failed;
    echo "  FAIL {$name}\n         expected " . substr( json_encode( $expected ), 0, 300 ) . "\n         got      " . substr( json_encode( $actual ), 0, 300 ) . "\n";
}

/** A site with this many blocks and roles, all restricted to the stored deny lists. */
function site( int $blocks, array $roles, array $denied = array() ): void {
    $GLOBALS['blocks'] = array_map( static fn( int $i ): string => sprintf( 'shop/block-%03d', $i ), range( 1, $blocks ) );
    $GLOBALS['site_roles']  = array( 'administrator' => array( 'name' => 'Administrator', 'capabilities' => array( 'edit_posts' => true ) ) );

    foreach ( $roles as $role ) {
        $GLOBALS['site_roles'][ $role ] = array( 'name' => $role, 'capabilities' => array( 'edit_posts' => true ) );
    }

    $GLOBALS['options'] = array( 'jpkcom_allow_blocks_settings' => array( 'roles' => $denied ) );
}

/**
 * The fields a browser submits for the matrix form, as name => value pairs in form order.
 */
function fields(): array {
    ob_start();
    jpkcom_allow_blocks_render_page();
    $html = (string) ob_get_clean();

    // The form that contains the table.
    foreach ( explode( '<form', $html ) as $form ) {
        if ( str_contains( $form, 'value="jpkcom_allow_blocks_save"' ) ) {
            $html = explode( '</form>', $form )[0];
        }
    }

    preg_match_all( '/<input\b[^>]*>/', $html, $inputs );
    $fields = array();

    foreach ( $inputs[0] as $input ) {
        preg_match( '/type="([^"]+)"/', $input, $type );
        preg_match( '/name="([^"]+)"/', $input, $name );
        preg_match( '/value="([^"]*)"/', $input, $value );

        if ( 'submit' === $type[1] || ( 'checkbox' === $type[1] && ! str_contains( $input, 'checked' ) ) ) {
            continue;
        }

        $fields[] = array( $name[1], $value[1] );
    }

    return $fields;
}

/** Untick boxes: list of "role block". */
function untick( array $fields, array $boxes ): array {
    $names = array_map( static fn( string $box ): string => vsprintf( 'allowed[%s][%s]', explode( ' ', $box ) ), $boxes );

    return array_values( array_filter( $fields, static fn( array $field ): bool => ! in_array( $field[0], $names, true ) ) );
}

/** Submit fields the way PHP receives them; returns the redirect. */
function submit( array $fields, int $max_input_vars = 1000 ): string {
    $query = implode( '&', array_map( static fn( array $field ): string => urlencode( $field[0] ) . '=' . urlencode( $field[1] ), array_slice( $fields, 0, $max_input_vars ) ) );
    // parse_str() applies the limit of this process, so parse in parts.
    $post = array();
    foreach ( array_chunk( explode( '&', $query ), 500 ) as $chunk ) {
        parse_str( implode( '&', $chunk ), $part );
        $rendered = array_merge( $post['rendered'] ?? array(), $part['rendered'] ?? array() );
        $post     = array_replace_recursive( $post, $part );
        if ( $rendered ) {
            $post['rendered'] = $rendered;
        }
    }

    $_POST = slash( $post );

    try {
        $GLOBALS['hooks']['admin_post_jpkcom_allow_blocks_save']();
    } catch ( Redirected $redirect ) {
        return preg_match( '/&(jpkcom-ab-.+)$/', $redirect->getMessage(), $m ) ? $m[1] : '';
    }

    return '';
}

/** The fields assets/admin.js sends: everything but the matrix inputs, plus one JSON field. */
function as_json( array $fields, ?string $json = null ): array {
    $matrix = array( 'rendered' => array(), 'roles' => array(), 'allowed' => array(), 'forget' => array() );
    $other  = array();

    foreach ( $fields as $field ) {
        if ( 'rendered_roles' === $field[0] ) {
            $matrix['roles']   = explode( ',', $field[1] );
            $matrix['allowed'] = array_fill_keys( $matrix['roles'], array() );
        }

        if ( 'rendered[]' === $field[0] ) {
            $matrix['rendered'][] = $field[1];
        } elseif ( preg_match( '/^allowed\[([^\]]+)\]\[([^\]]+)\]$/', $field[0], $m ) ) {
            $matrix['allowed'][ $m[1] ][] = $m[2];
        } elseif ( preg_match( '/^forget\[([^\]]+)\]$/', $field[0], $m ) ) {
            $matrix['forget'][] = $m[1];
        } else {
            $other[] = $field;
        }
    }

    $other[] = array( 'matrix', $json ?? (string) json_encode( $matrix ) );

    return $other;
}

/** Stored deny lists without empty ones. */
function denied(): array {
    return array_filter( jpkcom_allow_blocks_get_settings()['roles'] );
}

echo "jpkcom-allow-blocks: saving the matrix\n";

$roles = array( 'editor', 'author', 'contributor', 'shop_manager' );
$start = array( 'author' => array( 'shop/block-010' ) );

/* --- a form that fits ---------------------------------------------------- */

site( 100, $roles, $start );
check( 'an unchanged form is saved', submit( fields() ), 'jpkcom-ab-saved=1' );
check( 'and changes nothing', denied(), $start );
submit( untick( fields(), array( 'contributor shop/block-100' ) ) );
check( 'an unticked box is stored', denied(), $start + array( 'contributor' => array( 'shop/block-100' ) ) );

/* --- a form above max_input_vars, without JavaScript ------------------------ */

site( 293, $roles, $start );
$fields = fields();
check( 'the WooCommerce case has more than 1000 fields', count( $fields ) > 1000, true );

// Every cut position within one row and the last rows, not only the one limit.
$changed = array();
foreach ( array_merge( range( 990, 1005 ), range( count( $fields ) - 6, count( $fields ) - 1 ) ) as $limit ) {
    site( 293, $roles, $start );
    $answer = submit( $fields, $limit );
    if ( denied() !== $start || $answer !== 'jpkcom-ab-save-error=incomplete' ) {
        $changed[ $limit ] = $answer;
    }
}
check( 'a cut form is refused at every position and changes nothing', $changed, array() );

site( 293, $roles, $start );
check( 'a large form is accepted when the server takes all of it', submit( untick( $fields, array( 'author shop/block-293' ) ), 5000 ), 'jpkcom-ab-saved=1' );
check( 'and stored completely', denied(), array( 'author' => array( 'shop/block-010', 'shop/block-293' ) ) );

/* --- a page that was opened before the update ---------------------------------- */

// 3.1.5 rendered neither of these fields. With and without a cut at the end.
$old = array_values( array_filter( $fields, static fn( array $field ): bool => ! in_array( $field[0], array( 'rendered_roles', 'form_complete' ), true ) ) );
foreach ( array( 'complete' => 5000, 'cut' => 1000 ) as $label => $limit ) {
    site( 293, $roles, $start );
    check( "a {$label} form from before the update asks to reload the page", submit( $old, $limit ), 'jpkcom-ab-save-error=invalid' );
    check( '  and changes nothing', denied(), $start );
}

/* --- the JSON field --------------------------------------------------------- */

site( 293, $roles, $start );
check( 'the JSON field is accepted above the limit', submit( as_json( untick( $fields, array( 'author shop/block-293', 'shop_manager shop/block-001' ) ) ) ), 'jpkcom-ab-saved=1' );
check( 'and stored completely', denied(), array( 'author' => array( 'shop/block-010', 'shop/block-293' ), 'shop_manager' => array( 'shop/block-001' ) ) );

foreach ( array(
    'empty'             => '',
    'cut off'           => '{"rendered":["shop/block-001"],"roles":["edi',
    'a scalar'          => '1',
    'without rows'      => '{"roles":["editor"],"allowed":{"editor":[]},"forget":[]}',
    'without a role'    => '{"rendered":["shop/block-001"],"roles":["editor"],"allowed":{},"forget":[]}',
    'of the wrong type' => '{"rendered":["shop/block-001"],"roles":["editor"],"allowed":{"editor":[["x"]]},"forget":[]}',
) as $label => $json ) {
    site( 293, $roles, $start );
    check( "a JSON field that is {$label} is refused", submit( as_json( $fields, $json ) ), 'jpkcom-ab-save-error=invalid' );
    check( '  and changes nothing', denied(), $start );
}

/* --- roles that change while the form is open --------------------------------- */

foreach ( array( 'plain form' => false, 'JSON field' => true ) as $label => $json ) {
    site( 50, array( 'editor' ), array( 'editor' => array( 'shop/block-001' ) ) );
    $open = fields();
    $GLOBALS['site_roles']['shop_manager'] = array( 'name' => 'Shop manager', 'capabilities' => array( 'edit_posts' => true ) );
    submit( $json ? as_json( $open ) : $open );
    check( "a role added while the form was open is not blocked ({$label})", denied(), array( 'editor' => array( 'shop/block-001' ) ) );
}

/* --- forgetting a block ---------------------------------------------------------- */

site( 5, array( 'editor' ), array( 'editor' => array( 'gone/block' ) ) );
submit( as_json( array_merge( fields(), array( array( 'forget[gone/block]', '1' ) ) ) ) );
check( 'the JSON field carries "forget this block"', denied(), array() );

/* --- what the administrator is told ------------------------------------------------ */

if ( function_exists( 'jpkcom_allow_blocks_save_error_message' ) ) {
    check( 'both error codes have a message', array( '' !== jpkcom_allow_blocks_save_error_message( 'incomplete' ), '' !== jpkcom_allow_blocks_save_error_message( 'invalid' ) ), array( true, true ) );
    check( 'the one for an old page says to reload it', str_contains( jpkcom_allow_blocks_save_error_message( 'invalid' ), 'reload the page' ), true );
    check( 'an unknown code has none', jpkcom_allow_blocks_save_error_message( 'x' ), '' );
}

$_GET = array( 'jpkcom-ab-save-error' => 'incomplete' );
ob_start();
jpkcom_allow_blocks_render_page();
$html = (string) ob_get_clean();
check( 'the refusal is shown on the page', str_contains( $html, 'Nothing was saved' ), true );
$_GET = array();
ob_start();
jpkcom_allow_blocks_render_page();
check( 'no limit warning on a small site', str_contains( (string) ob_get_clean(), '<noscript>' ), false );
site( 293, $roles );
ob_start();
jpkcom_allow_blocks_render_page();
check( 'a limit warning without JavaScript on a large one', str_contains( (string) ob_get_clean(), '<noscript>' ), 0 < (int) ini_get( 'max_input_vars' ) && (int) ini_get( 'max_input_vars' ) < 1500 );

printf( "\n  %d passed, %d failed\n", $passed, $failed );
exit( $failed > 0 ? 1 : 0 );
