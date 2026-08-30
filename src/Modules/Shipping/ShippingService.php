<?php
/**
 * ShippingService — compatibility alias for ShippingManager.
 *
 * The test suite and some integrations reference TitanCart\Modules\Shipping\ShippingService.
 * The canonical class is ShippingManager; this alias keeps both names working.
 *
 * @package TitanCart\Modules\Shipping
 */

namespace TitanCart\Modules\Shipping;

defined( 'ABSPATH' ) || exit;

class ShippingService extends ShippingManager {}
