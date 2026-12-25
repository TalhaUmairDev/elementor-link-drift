<?php
/**
 * Plugin Name: Link Drift for Elementor
 * Description: Compare stored Elementor link controls across a WordPress migration.
 * Version: 1.0.0
 * Requires PHP: 7.4
 */
namespace TalhaUmairDev\LinkDrift;
defined( 'ABSPATH' ) || exit;

function host( string $url ): string {
    return strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
}

// Store the host for stale-domain detection. Never serialize raw query values.
function fingerprint( string $url ): array {
    $domain = host( $url );
    $target = $url;
    if ( $domain ) {
        $parts = parse_url( $url );
        $target = ( $parts['path'] ?? '/' ) . '?' . ( $parts['query'] ?? '' ) . '#' . ( $parts['fragment'] ?? '' );
    }
    return [ 'host' => $domain, 'digest' => hash( 'sha256', $target ) ];
}

function controls( array $settings, string $key, array &$links ): void {
    foreach ( $settings as $name => $value ) {
        $path = $key . '/' . rawurlencode( (string) $name );
        if ( is_array( $value ) ) {
            controls( $value, $path, $links );
        } elseif ( 'url' === $name && is_string( $value ) && '' !== trim( $value ) ) {
            $links[ $path ] = fingerprint( trim( $value ) );
        }
    }
}

function collect( array $nodes, int $post, array &$links ): void {
    foreach ( $nodes as $node ) {
        if ( ! is_array( $node ) || empty( $node['id'] ) ) {
            throw new \UnexpectedValueException( "Invalid Elementor element on post $post" );
        }
        $id = rawurlencode( (string) $node['id'] );
        $type = rawurlencode( $node['widgetType'] ?? $node['elType'] ?? 'element' );
        controls( $node['settings'] ?? [], "$post/$id/$type", $links );
        collect( $node['elements'] ?? [], $post, $links );
    }
}

function compare( array $before, array $after ): array {
    foreach ( [ $before, $after ] as $snapshot ) {
        if ( 1 !== ( $snapshot['version'] ?? null ) || empty( $snapshot['host'] ) || ! is_array( $snapshot['links'] ?? null ) ) {
            throw new \InvalidArgumentException( 'Expected a version 1 Link Drift snapshot.' );
        }
        foreach ( $snapshot['links'] as $link ) {
            if ( ! is_string( $link['host'] ?? null ) || ! is_string( $link['digest'] ?? null ) ) {
                throw new \InvalidArgumentException( 'Malformed link record.' );
            }
        }
    }
    $issues = [];
    $from = $before['host'];
    $to = $after['host'];
    foreach ( $before['links'] as $key => $old ) {
        $new = $after['links'][ $key ] ?? null;
        if ( null === $new ) {
            $issues[ $key ] = 'missing';
            continue;
        }
        $expected = $old['host'] === $from ? $to : $old['host'];
        if ( $new['host'] !== $expected || $new['digest'] !== $old['digest'] ) {
            $issues[ $key ] = 'changed';
        }
    }
    // New widgets can also carry copied staging URLs.
    foreach ( $after['links'] as $key => $new ) {
        if ( $from !== $to && $new['host'] === $from ) {
            $issues[ $key ] = 'stale-host';
        }
    }
    ksort( $issues );
    return $issues;
}

function snapshot(): array {
    global $wpdb;
    $last = 0;
    $links = [];
    $pages = 0;
    do {
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             WHERE p.ID > %d AND p.post_status = 'publish'
             AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m
                         WHERE m.post_id = p.ID AND m.meta_key = '_elementor_data')
             ORDER BY p.ID ASC LIMIT 100", $last
        ) );
        if ( $wpdb->last_error ) {
            throw new \RuntimeException( 'Could not query Elementor documents.' );
        }
        foreach ( $ids as $id ) {
            $last = (int) $id;
            $raw = get_post_meta( $last, '_elementor_data', true );
            if ( '' === $raw ) {
                continue;
            }
            $nodes = is_array( $raw ) ? $raw : json_decode( $raw, true );
            if ( ! is_array( $nodes ) ) {
                throw new \UnexpectedValueException( "Unreadable Elementor data on post $last" );
            }
            collect( $nodes, $last, $links );
            ++$pages;
        }
    } while ( 100 === count( $ids ) );
    if ( ! $pages ) {
        throw new \RuntimeException( 'No published Elementor documents found.' );
    }
    ksort( $links );
    return [ 'version' => 1, 'host' => host( home_url() ), 'documents' => $pages, 'links' => $links ];
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    \WP_CLI::add_command( 'link-drift snapshot', static function () {
        try {
            \WP_CLI::line( json_encode( snapshot(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
        } catch ( \Throwable $error ) {
            \WP_CLI::error( $error->getMessage() );
        }
    } );
    \WP_CLI::add_command( 'link-drift check', static function () {
        try {
            $before = json_decode( stream_get_contents( STDIN ), true, 512, JSON_THROW_ON_ERROR );
            if ( empty( $before['links'] ) ) {
                throw new \InvalidArgumentException( 'Baseline has no link controls.' );
            }
            $current = snapshot();
            $issues = compare( $before, $current );
            foreach ( $issues as $key => $reason ) {
                \WP_CLI::line( $reason . "\t" . $key );
            }
            if ( $issues ) {
                \WP_CLI::error( count( $issues ) . ' controls need review.' );
            }
            \WP_CLI::success( count( $before['links'] ) . ' baseline controls matched.' );
        } catch ( \Throwable $error ) {
            \WP_CLI::error( $error->getMessage() );
        }
    } );
}
