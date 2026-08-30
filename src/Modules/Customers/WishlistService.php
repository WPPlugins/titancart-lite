<?php
/**
 * Customers\WishlistService — namespace/name compatibility alias.
 *
 * The test suite references TitanCart\Modules\Customers\WishlistService.
 * The canonical class is TitanCart\Modules\Wishlist\WishlistManager.
 * This subclass bridges both the namespace and name difference.
 *
 * @package TitanCart\Modules\Customers
 */

namespace TitanCart\Modules\Customers;

use TitanCart\Modules\Wishlist\WishlistManager;

defined( 'ABSPATH' ) || exit;

class WishlistService extends WishlistManager {}
