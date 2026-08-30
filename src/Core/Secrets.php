<?php
/**
 * Shared secret-handling contract for REST responses.
 *
 * ONE sentinel, referenced by every module that masks stored credentials at
 * the REST boundary. Hoisted at S430 from four hardcoded copies across two
 * modules (PaymentsController L204/L285, ShippingController L678 + docblock):
 * if the copies ever drifted, the write-side merge would stop recognising the
 * sentinel and write literal bullets over a live credential — a security
 * failure, not a style one.
 *
 * ══ THE CONTRACT (established by Payments, adopted by Shipping at S429) ══
 *
 * READ:  a non-empty stored credential is replaced by MASK before the row
 *        leaves the API. An EMPTY credential is NOT masked — masking it would
 *        claim a credential exists, and the write path would then "preserve"
 *        that nothing forever.
 *
 * WRITE: an incoming value equal to MASK means "keep the stored value".
 *        (Shipping additionally treats '' and null as "unchanged";
 *        Payments' established contract lets '' clear the key — each module
 *        documents its own write semantics at its merge site.)
 *
 * ⚠️ Masking belongs at the REST boundary and NOWHERE BELOW IT: managers and
 * services read the REAL credential to sign live gateway/carrier calls
 * (e.g. ShippingManager::get_realtime_rates() L1032/L1038). Masking below
 * the boundary breaks live calls at runtime — a failure no save-path test
 * will catch.
 *
 * Deliberately WordPress-free: part of the portable core.
 *
 * @package TitanCart\Core
 */

namespace TitanCart\Core;

defined( 'ABSPATH' ) || exit;

final class Secrets {

	/**
	 * Placeholder returned in place of a stored credential.
	 *
	 * Eight U+2022 BULLET characters. Byte-identical everywhere by
	 * construction — this constant is the only definition.
	 */
	public const MASK = '••••••••';
}
