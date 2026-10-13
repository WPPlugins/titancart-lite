<?php
/**
 * PageHeader — the ONE renderer for the storefront page-header banner
 * (shop / category / tag / product / cart / checkout / account / search /
 * gift cards / order received). Replaces six copy-pasted template blocks
 * (0.2.36) that each read the titancart-theme Customizer mods.
 *
 * Styles (Settings → General → Page Header):
 *   auto     what the site did before 0.2.36 — full hero when a TitanCart
 *            theme is active, otherwise the template's own compact strip
 *   hero     full-width band on every theme; image, height, focal point,
 *            overlay, alignment all from settings
 *   compact  slim strip: breadcrumb + title, on every theme
 *
 * Image resolution for a category page (first match wins):
 *   category (mode custom) → nearest ancestor (mode custom) → page (Shop)
 *   → site default → legacy titancart-theme Customizer mods. Any level may
 *   also HIDE the header. Every other page: page → default → legacy.
 *
 * Markup keeps the .tc-shop__banner / --theme / --has-image classes so
 * Prism's per-preset CSS override (and any theme CSS) still applies; a core
 * image wins over Prism's because it is inline.
 *
 * @package TitanCart\Storefront
 */

namespace TitanCart\Storefront;

defined( 'ABSPATH' ) || exit;

use TitanCart\Services\SettingsService;

class PageHeader {

    const SECTION = 'page_header';

    /** Storefront pages that carry a header. slug => label (settings UI). */
    public static function pages(): array {
        return [
            'shop'           => 'Shop & Categories',
            'brands'         => 'Brands',
            'product'        => 'Product',
            'cart'           => 'Cart',
            'checkout'       => 'Checkout',
            'account'        => 'My Account',
            'search'         => 'Search',
            'gift_cards'     => 'Gift Cards',
            'order_received' => 'Order Received',
        ];
    }

    public static function positions(): array {
        return [
            'center center' => 'Center',
            'center top'    => 'Top',
            'center bottom' => 'Bottom',
            'left center'   => 'Left',
            'right center'  => 'Right',
        ];
    }

    /**
     * Render the header for a page.
     *
     * @param array $ctx {
     *   page         string  One of pages() keys.
     *   title        string  Heading (already filtered by the template).
     *   crumbs       array   [ ['label'=>..,'url'=>..], … ] — last item is current (url optional).
     *   category_id  int     Category page only.
     * }
     * @return bool True when something was printed. False = 'auto' on a
     *              non-TitanCart theme: the template prints its own legacy strip.
     */
    public static function render( array $ctx ): bool {
        $r = self::resolve( $ctx );
        if ( $r === null ) {
            return false;
        }
        if ( $r['style'] === 'none' ) {
            return true; // hidden on purpose — template must not print a fallback
        }

        $is_hero = $r['style'] === 'hero';
        $cls     = 'tc-shop__banner tc-shop__banner--' . $r['style'];
        $style   = '';
        if ( $is_hero ) {
            $cls .= ' tc-shop__banner--theme';
            if ( $r['image'] !== '' ) {
                $cls   .= ' tc-shop__banner--has-image';
                $style .= 'background-image:url(' . esc_url( $r['image'] ) . ');background-size:cover;background-repeat:no-repeat;background-position:' . esc_attr( $r['position'] ) . ';';
                if ( $r['image_dark'] !== '' ) {
                    $cls   .= ' tc-shop__banner--has-dark-image';
                    $style .= '--tc-banner-img-dark:url(' . esc_url( $r['image_dark'] ) . ');';
                }
            } elseif ( $r['bg_color'] !== '' ) {
                $style .= 'background:' . esc_attr( $r['bg_color'] ) . ';';
            }
            if ( $r['height'] > 0 ) {
                $style .= 'height:' . (int) $r['height'] . 'px;';
            }
            if ( $r['align'] === 'left' ) {
                $cls .= ' tc-shop__banner--left';
            }
        }

        echo '<section class="' . esc_attr( $cls ) . '"' . ( $style !== '' ? ' style="' . $style . '"' : '' ) . '>';
        if ( $is_hero && $r['image'] !== '' && $r['overlay'] !== '' ) {
            echo '<div class="tc-shop__banner-overlay" style="background:' . esc_attr( $r['overlay'] ) . ';position:absolute;top:0;left:0;right:0;bottom:0;"></div>';
        }
        echo '<div class="tc-shop__banner-inner">';
        if ( ! $is_hero ) {
            // Compact = the breadcrumb trail only (Sean, Sep 30): no page title,
            // the page's own heading does that job. Alignment setting is hero-only.
            self::crumbs( $ctx['crumbs'] ?? [] );
            echo '</div></section>';
            return true;
        }
        if ( $r['title'] !== '' ) {
            // h2, as the six legacy blocks used: the product page already has its
            // own h1 (the product name) and must not get a second one.
            echo '<h2 class="tc-shop__banner-title">' . esc_html( $r['title'] ) . '</h2>';
        }
        if ( $r['show_breadcrumb'] ) {
            self::crumbs( $ctx['crumbs'] ?? [] );
        }
        echo '</div></section>';
        return true;
    }

    /**
     * @return array|null null = auto on a non-TitanCart theme (legacy strip).
     */
    public static function resolve( array $ctx ): ?array {
        $page  = (string) ( $ctx['page'] ?? 'shop' );
        $theme = defined( 'TITANCART_THEME_ACTIVE' );
        $style = (string) self::get( 'style', 'auto' );
        if ( ! in_array( $style, [ 'auto', 'hero', 'compact' ], true ) ) {
            $style = 'auto';
        }
        if ( $style === 'auto' ) {
            if ( ! $theme ) {
                return null;
            }
            $style = 'hero';
        }

        $out = [
            'style'           => $style,
            'title'           => (string) ( $ctx['title'] ?? '' ),
            'image'           => '',
            'image_dark'      => '',
            'height'          => (int) self::get( 'height', 280 ),
            'position'        => self::position( (string) self::get( 'position', 'center center' ) ),
            'overlay'         => self::overlay(),
            'bg_color'        => self::color( (string) self::get( 'bg_color', '' ) ),
            'align'           => self::get( 'align', 'center' ) === 'left' ? 'left' : 'center',
            'show_breadcrumb' => self::get( 'show_breadcrumb', '1' ) === '1',
        ];

        // ── Category chain (category page only) ──
        $decided = false;
        if ( $page === 'shop' && ! empty( $ctx['category_id'] ) ) {
            foreach ( self::category_chain( (int) $ctx['category_id'] ) as $cid ) {
                $mode = (string) self::get( "cat_{$cid}_mode", 'inherit' );
                if ( $mode === 'hide' ) {
                    $out['style'] = 'none';
                    return $out;
                }
                if ( $mode === 'custom' ) {
                    $out['image']      = (string) self::get( "cat_{$cid}_image", '' );
                    $out['image_dark'] = (string) self::get( "cat_{$cid}_image_dark", '' );
                    // Title override applies to that category only; a subcategory
                    // inheriting the parent's image keeps its own name.
                    $t = trim( (string) self::get( "cat_{$cid}_title", '' ) );
                    if ( $t !== '' && $cid === (int) $ctx['category_id'] ) {
                        $out['title'] = $t;
                    }
                    $decided = true;
                    break;
                }
            }
        }

        // ── Page level ──
        $pmode = (string) self::get( "page_{$page}_mode", 'default' );
        if ( $pmode === 'hide' ) {
            $out['style'] = 'none';
            return $out;
        }
        if ( $pmode === 'custom' ) {
            if ( ! $decided ) {
                $out['image']      = (string) self::get( "page_{$page}_image", '' );
                $out['image_dark'] = (string) self::get( "page_{$page}_image_dark", '' );
                $decided = true;
            }
            $t = trim( (string) self::get( "page_{$page}_title", '' ) );
            if ( $t !== '' && $out['title'] === (string) ( $ctx['title'] ?? '' ) ) {
                $out['title'] = $t;
            }
        }

        // ── Site default → legacy Customizer mods ──
        if ( ! $decided ) {
            $out['image']      = (string) self::get( 'image', '' );
            $out['image_dark'] = (string) self::get( 'image_dark', '' );
            if ( $out['image'] === '' && $theme ) {
                $legacy = (int) get_theme_mod( 'tct_shop_banner_image', 0 );
                if ( $legacy ) {
                    $out['image'] = (string) wp_get_attachment_image_url( $legacy, 'full' );
                    $dark = (int) get_theme_mod( 'tct_shop_banner_image_dark', 0 );
                    if ( $dark ) {
                        $out['image_dark'] = (string) wp_get_attachment_image_url( $dark, 'full' );
                    }
                    if ( ! self::has( 'position' ) ) {
                        $out['position'] = self::position( (string) get_theme_mod( 'tct_shop_banner_position', 'center center' ) );
                    }
                    if ( ! self::has( 'height' ) ) {
                        $out['height'] = (int) get_theme_mod( 'tct_shop_banner_height', 280 );
                    }
                }
            }
        }

        return $out;
    }

    /* ── helpers ─────────────────────────────────────────────────────────── */

    private static function crumbs( array $crumbs ): void {
        if ( empty( $crumbs ) ) {
            return;
        }
        $n = count( $crumbs );
        echo '<nav class="tc-breadcrumb tc-breadcrumb--centered" aria-label="Breadcrumb">';
        foreach ( $crumbs as $i => $c ) {
            if ( $i > 0 ) {
                echo '<i class="bi bi-chevron-right" aria-hidden="true"></i>';
            }
            $label = esc_html( (string) ( $c['label'] ?? '' ) );
            if ( $i === $n - 1 || empty( $c['url'] ) ) {
                echo '<span class="tc-breadcrumb__current">' . $label . '</span>';
            } else {
                echo '<a href="' . esc_url( $c['url'] ) . '">' . $label . '</a>';
            }
        }
        echo '</nav>';
    }

    /** Category id followed by its ancestors, nearest first. */
    public static function category_chain( int $id ): array {
        $chain = [];
        $db    = titancart_db();
        $t     = $db->table( 'categories' );
        $guard = 20;
        while ( $id > 0 && $guard-- > 0 && ! in_array( $id, $chain, true ) ) {
            $chain[] = $id;
            try {
                $id = (int) $db->getField( "SELECT parent_id FROM {$t} WHERE id = ?i", $id );
            } catch ( \Throwable $e ) {
                break;
            }
        }
        return $chain;
    }

    private static function get( string $key, $default = '' ) {
        return SettingsService::get( self::SECTION, $key, (string) $default );
    }

    /** True when the merchant saved a non-blank value for the key. */
    private static function has( string $key ): bool {
        return trim( (string) SettingsService::get( self::SECTION, $key, '' ) ) !== '';
    }

    private static function position( string $p ): string {
        return isset( self::positions()[ $p ] ) ? $p : 'center center';
    }

    private static function color( string $c ): string {
        return preg_match( '/^#[0-9a-fA-F]{6}$/', $c ) ? $c : '';
    }

    /** Overlay colour + opacity (0–100) → rgba(); '' when opacity is 0. */
    private static function overlay(): string {
        $hex = self::color( (string) self::get( 'overlay_color', '#000000' ) ) ?: '#000000';
        $op  = max( 0, min( 100, (int) self::get( 'overlay_opacity', 45 ) ) );
        if ( $op === 0 ) {
            return '';
        }
        [ $r, $g, $b ] = sscanf( $hex, '#%02x%02x%02x' );
        return sprintf( 'rgba(%d,%d,%d,%.2f)', $r, $g, $b, $op / 100 );
    }
}
