<?php
use function TalhaUmairDev\LinkDrift\{collect,compare,fingerprint};
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/elementor-link-drift.php';
function check( $ok, $label ) {
    if ( ! $ok ) { throw new RuntimeException( $label ); }
    echo "PASS $label\n";
}
$links = [];
$button = [
    'id' => 'a42', 'widgetType' => 'button',
    'settings' => [ 'link' => [ 'url' => 'https://old.example/shop?ref=private#top' ] ],
];
collect( [ [ 'id' => 'row', 'elType' => 'container', 'elements' => [ $button ] ] ], 8, $links );
$key = '8/a42/button/link/url';
check( isset( $links[ $key ] ), 'Nested widget locator' );
check( false === strpos( json_encode( $links ), 'private' ), 'Omit raw query values' );
$old = [ 'host' => 'old.example', 'version' => 1, 'links' => $links ];
$new = array_replace( $old, [ 'host' => 'new.example' ] );
check( compare( $old, $new ) === [ $key => 'stale-host' ], 'Unmigrated hostname' );
$new['links'][ $key ] = fingerprint( 'https://new.example/shop?ref=private#top' );
check( ! compare( $old, $new ), 'Expected domain replacement' );
$new['links'][ $key ] = fingerprint( 'https://new.example/shop?ref=other#top' );
check( compare( $old, $new )[ $key ] === 'changed', 'Changed query' );
$new['links'] = [];
check( compare( $old, $new )[ $key ] === 'missing', 'Deleted button' );
$new['links']['extra'] = fingerprint( '//old.example/help' );
check( compare( $old, $new )['extra'] === 'stale-host', 'Copied staging URL on new widget' );
$new['links'][ $key ] = fingerprint( 'https://old.example.org/shop?ref=private#top' );
check( compare( $old, $new )[ $key ] === 'changed', 'Exact host comparison' );
check( ! compare( $old, $old ), 'Same-domain release' );
try {
    compare( [], $old );
    throw new RuntimeException( 'Invalid snapshot accepted' );
} catch ( InvalidArgumentException $e ) {
    echo "PASS Reject unknown snapshot format\n";
}
