<?php
/**
 * TaxService — compatibility alias for TaxManager.
 *
 * The test suite and some integrations reference TitanCart\Modules\Tax\TaxService.
 * The canonical class is TaxManager; this alias keeps both names working.
 *
 * @package TitanCart\Modules\Tax
 */

namespace TitanCart\Modules\Tax;

defined( 'ABSPATH' ) || exit;

class TaxService extends TaxManager {}
