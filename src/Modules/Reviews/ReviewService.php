<?php
/**
 * ReviewService — compatibility alias for ReviewManager.
 *
 * The test suite references TitanCart\Modules\Reviews\ReviewService.
 * The canonical class is ReviewManager; this alias keeps both names working.
 *
 * @package TitanCart\Modules\Reviews
 */

namespace TitanCart\Modules\Reviews;

defined( 'ABSPATH' ) || exit;

class ReviewService extends ReviewManager {}
