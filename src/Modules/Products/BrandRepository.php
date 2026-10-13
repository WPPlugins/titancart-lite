<?php
/**
 * BrandRepository — read path for brand pages (0.2.44).
 *
 * A brand in TitanCart is a CHOICE of an attribute whose purpose is 'brand'
 * (a `tc_product_feature_variants` row under a `tc_product_features` row with
 * purpose = 'brand'). This class is the one place that turns those rows into
 * brand pages: slug, address, logo, description, SEO fields and the product
 * count. Every brand-purpose attribute in the store contributes its choices to
 * ONE shared set of addresses under the brands prefix (Sean, Oct 7 2026,
 * decision C), so slugs are unique across all of them.
 *
 * Public contract for themes and the Elementor extension (which may not write
 * SQL against TitanCart tables): get_list() / get_by_slug() here, and the
 * titancart_get_brands() / titancart_brand_url() / titancart_brands_url()
 * helpers in titancart.php.
 *
 * @package TitanCart\Modules\Products
 */

namespace TitanCart\Modules\Products;

defined( 'ABSPATH' ) || exit;

use TitanCart\Services\SeoService;

class BrandRepository {

    /** Attribute purpose that makes a choice a brand. */
    public const PURPOSE = 'brand';

    /** WordPress image size used for the logo URL on lists and pages. */
    public const LOGO_SIZE = 'medium';

    private $db;

    public function __construct() {
        $this->db = \titancart_db();
    }

    /* ──────────────────────────────────────────────────────────────────────────
     * Lists
     * ────────────────────────────────────────────────────────────────────────── */

    /**
     * List the store's brands.
     *
     * @param array $args {
     *     @type bool   $with_products  Only brands that have at least one active product. Default true.
     *     @type bool   $include_hidden Include choices whose status is 'disabled'. Default false.
     *     @type int    $limit          0 = all.
     *     @type string $order          'attribute' (the attribute's own choice order, attributes by
     *                                  position) or 'name' (A–Z). Default 'attribute'.
     *     @type int    $feature_id     Restrict to one brand attribute. 0 = every brand attribute.
     * }
     * @param string $lang
     * @return array<int, array{id:int,feature_id:int,name:string,slug:string,url:string,logo_id:int,logo_url:string,website_url:string,description:string,product_count:int,status:string}>
     */
    public function get_list( array $args = [], string $lang = 'en' ): array {
        $args = array_merge( [
            'with_products'  => true,
            'include_hidden' => false,
            'limit'          => 0,
            'order'          => 'attribute',
            'feature_id'     => 0,
        ], $args );

        $tV  = $this->db->table( 'product_feature_variants' );
        $tVT = $this->db->table( 'product_feature_variant_translations' );
        $tF  = $this->db->table( 'product_features' );

        $where  = [ "f.purpose = ?s", "f.status = 'active'" ];
        $params = [ $lang, self::PURPOSE ];

        if ( ! $args['include_hidden'] ) {
            $where[] = "v.status = 'active'";
        }
        if ( (int) $args['feature_id'] > 0 ) {
            $where[]  = "v.feature_id = ?i";
            $params[] = (int) $args['feature_id'];
        }
        if ( $args['with_products'] ) {
            $where[] = "COALESCE(pc.product_count, 0) > 0";
        }

        $order = $args['order'] === 'name'
            ? "vt.name" . FeatureValueOrder::collate() . " ASC, v.id ASC"
            : "f.position ASC, f.id ASC, " . FeatureValueOrder::clause( 'f', 'v', 'vt' );

        $limit = (int) $args['limit'] > 0 ? "LIMIT " . (int) $args['limit'] : '';

        // One query: the product count is a derived table grouped by choice, so
        // a store with 200 brands still costs one round trip.
        $rows = $this->db->getArray(
            "SELECT v.id, v.feature_id, v.slug, v.logo_id, v.website_url, v.status,
                    vt.name, vt.description, vt.meta_title, vt.meta_desc,
                    COALESCE(pc.product_count, 0) AS product_count
             FROM {$tV} v
             INNER JOIN {$tF} f ON f.id = v.feature_id
             LEFT JOIN {$tVT} vt ON vt.variant_id = v.id AND vt.language_code = ?s
             LEFT JOIN ( " . $this->count_subquery() . " ) pc ON pc.variant_id = v.id
             WHERE " . implode( ' AND ', $where ) . "
             ORDER BY {$order}
             {$limit}",
            ...$params
        );

        return array_map( [ $this, 'shape' ], $rows );
    }

    /**
     * One brand by its slug, or null when no such brand exists. A hidden
     * choice IS returned (status 'disabled') so the caller can 404 it; a
     * choice under a disabled attribute is not a brand and returns null.
     */
    public function get_by_slug( string $slug, string $lang = 'en' ): ?array {
        $slug = trim( $slug );
        if ( $slug === '' ) {
            return null;
        }
        $tV  = $this->db->table( 'product_feature_variants' );
        $tVT = $this->db->table( 'product_feature_variant_translations' );
        $tF  = $this->db->table( 'product_features' );

        $row = $this->db->getRow(
            "SELECT v.id, v.feature_id, v.slug, v.logo_id, v.website_url, v.status,
                    vt.name, vt.description, vt.meta_title, vt.meta_desc,
                    COALESCE(pc.product_count, 0) AS product_count
             FROM {$tV} v
             INNER JOIN {$tF} f ON f.id = v.feature_id AND f.purpose = ?s AND f.status = 'active'
             LEFT JOIN {$tVT} vt ON vt.variant_id = v.id AND vt.language_code = ?s
             LEFT JOIN ( " . $this->count_subquery() . " ) pc ON pc.variant_id = v.id
             WHERE v.slug = ?s
             LIMIT 1",
            self::PURPOSE,
            $lang,
            $slug
        );

        return $row ? $this->shape( $row ) : null;
    }

    /**
     * Ids of the listable products carrying this brand choice. Feeds
     * ProductRepository::get_list()'s `ids` param the way the tag archive does,
     * so sort / price / availability / attribute filters compose on top.
     *
     * @return int[]
     */
    public function get_product_ids( int $variant_id ): array {
        if ( $variant_id <= 0 ) {
            return [];
        }
        $tFV = $this->db->table( 'product_feature_values' );
        $tP  = $this->db->table( 'products' );
        return array_map( 'intval', $this->db->getColumn(
            "SELECT DISTINCT fv.product_id
             FROM {$tFV} fv
             INNER JOIN {$tP} p ON p.id = fv.product_id
             WHERE fv.variant_id = ?i
               AND p.status = 'active'
               AND p.deleted_at IS NULL",
            $variant_id
        ) );
    }

    /**
     * Brand page address for a choice id, or '' when the choice is not a live
     * brand (hidden, slug-less, or not under an active brand attribute).
     * Used by the product page, which already holds the variant id.
     */
    public function url_for_variant( int $variant_id ): string {
        if ( $variant_id <= 0 ) {
            return '';
        }
        $tV = $this->db->table( 'product_feature_variants' );
        $tF = $this->db->table( 'product_features' );
        $slug = $this->db->getField(
            "SELECT v.slug FROM {$tV} v
             INNER JOIN {$tF} f ON f.id = v.feature_id AND f.purpose = ?s AND f.status = 'active'
             WHERE v.id = ?i AND v.status = 'active' LIMIT 1",
            self::PURPOSE,
            $variant_id
        );
        return ( is_string( $slug ) && $slug !== '' ) ? self::url( $slug ) : '';
    }

    /* ──────────────────────────────────────────────────────────────────────────
     * Slugs
     * ────────────────────────────────────────────────────────────────────────── */

    /**
     * A slug that no other brand choice in the store uses. Uniqueness spans
     * every brand-purpose attribute because they share one address space.
     * Mirrors CategoryRepository::unique_slug() (numeric suffix loop).
     */
    public static function unique_slug( string $base, int $exclude_variant_id = 0 ): string {
        $db   = \titancart_db();
        $tV   = $db->table( 'product_feature_variants' );
        $tF   = $db->table( 'product_features' );
        $base = SeoService::slugify( $base );
        if ( $base === 'item' ) {
            $base = 'brand';
        }
        $slug   = $base;
        $suffix = 2;
        while ( true ) {
            $taken = (int) $db->getField(
                "SELECT COUNT(*) FROM {$tV} v
                 INNER JOIN {$tF} f ON f.id = v.feature_id AND f.purpose = ?s
                 WHERE v.slug = ?s AND v.id != ?i",
                self::PURPOSE,
                $slug,
                $exclude_variant_id
            );
            if ( $taken === 0 ) {
                return $slug;
            }
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }
    }

    /* ──────────────────────────────────────────────────────────────────────────
     * URLs + images
     * ────────────────────────────────────────────────────────────────────────── */

    /** Brand page address from a slug. */
    public static function url( string $slug ): string {
        return SeoService::brand_url( $slug );
    }

    /** The all-brands page. */
    public static function list_url(): string {
        return SeoService::brands_url();
    }

    /** Logo URL for a WordPress attachment id ('' when none / deleted). */
    public static function logo_url( $logo_id, string $size = self::LOGO_SIZE ): string {
        $logo_id = (int) $logo_id;
        if ( $logo_id <= 0 ) {
            return '';
        }
        $url = \wp_get_attachment_image_url( $logo_id, $size );
        return $url ? (string) $url : '';
    }

    /* ──────────────────────────────────────────────────────────────────────────
     * Internals
     * ────────────────────────────────────────────────────────────────────────── */

    /** Derived table: variant_id → count of listable products carrying it. */
    private function count_subquery(): string {
        $tFV = $this->db->table( 'product_feature_values' );
        $tP  = $this->db->table( 'products' );
        return "SELECT fv.variant_id, COUNT(DISTINCT fv.product_id) AS product_count
                FROM {$tFV} fv
                INNER JOIN {$tP} p ON p.id = fv.product_id
                WHERE fv.variant_id IS NOT NULL
                  AND p.status = 'active'
                  AND p.deleted_at IS NULL
                  AND p.parent_id = 0
                GROUP BY fv.variant_id";
    }

    /** Normalise a raw row into the public shape. */
    private function shape( array $r ): array {
        $slug = (string) ( $r['slug'] ?? '' );
        return [
            'id'            => (int) $r['id'],
            'feature_id'    => (int) $r['feature_id'],
            'name'          => (string) ( $r['name'] ?? '' ),
            'slug'          => $slug,
            'url'           => $slug !== '' ? self::url( $slug ) : '',
            'logo_id'       => (int) ( $r['logo_id'] ?? 0 ),
            'logo_url'      => self::logo_url( $r['logo_id'] ?? 0 ),
            'website_url'   => (string) ( $r['website_url'] ?? '' ),
            'description'   => (string) ( $r['description'] ?? '' ),
            'meta_title'    => (string) ( $r['meta_title'] ?? '' ),
            'meta_desc'     => (string) ( $r['meta_desc'] ?? '' ),
            'product_count' => (int) ( $r['product_count'] ?? 0 ),
            'status'        => (string) ( $r['status'] ?? 'active' ),
        ];
    }
}
