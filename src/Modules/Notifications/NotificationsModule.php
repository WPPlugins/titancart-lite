<?php
/**
 * TitanCart Notifications Module
 *
 * Wires the admin notification source (event listeners on the engine's own
 * action hooks) and registers the REST surface the SPA bell consumes.
 *
 * KI-26 (S304). Self-contained: own table/ORM (NotificationManager), own REST
 * (NotificationsController, titancart/v1/notifications), and WordPress actions
 * only as the thin event layer — the listeners hook the same `titancart_order_committed`
 * / `tcmp_vendor_created` / `titancart_product_low_stock` actions the engine and
 * marketplace already fire.
 *
 * @package TitanCart\Modules\Notifications
 */

namespace TitanCart\Modules\Notifications;

use TitanCart\REST\Notifications\NotificationsController;

defined( 'ABSPATH' ) || exit;

class NotificationsModule {

	public static function init(): void {
		// Event sources → notifications.
		// Genuine paid commit (fired once per order) — NOT titancart_order_placed,
		// which fires before the payment outcome is known / on declined orders.
		add_action( 'titancart_order_committed', [ NotificationManager::class, 'on_order_committed' ], 20, 1 );
		// Marketplace vendor applications. The action only fires where the
		// marketplace extension is active, so this self-disables on a plain store.
		add_action( 'tcmp_vendor_created', [ NotificationManager::class, 'on_vendor_created' ], 10, 3 );
		// Low stock (S527, B58). ProductRepository::update_stock() fires this once
		// per crossing INTO the band (#359); the listener e-mails the store
		// administrator with the "Product Low Stock Notification" template,
		// honouring the Settings → Notifications toggle and the template status.
		add_action( 'titancart_product_low_stock', [ NotificationManager::class, 'on_product_low_stock' ], 10, 2 );
		// F22 + F34 (S545): Services\StockEvents fires these on shutdown for every
		// stock writer — a restock mails the product's waitlist; several products
		// entering the low-stock band in one request get one digest mail.
		add_action( 'titancart_product_back_in_stock',      [ NotificationManager::class, 'on_product_back_in_stock' ], 10, 2 );
		add_action( 'titancart_products_low_stock_digest',  [ NotificationManager::class, 'on_products_low_stock_digest' ], 10, 1 );

		// B77 slice 1 (S539): the events that had a hook but no sender — now mailed
		// through TemplateMailer (toggle + template honoured; the admin receivers
		// default OFF via the event schema).
		add_action( 'titancart_customer_registered',     [ NotificationManager::class, 'on_customer_registered' ], 10, 4 );
		add_action( 'titancart_customer_status_changed', [ NotificationManager::class, 'on_customer_status_changed' ], 10, 3 );
		add_action( 'titancart_review_created',          [ NotificationManager::class, 'on_review_created' ], 10, 4 );
		// B80 (S544): account.updated — the customer's OWN profile change (source
		// 'customer'); an administrator's edit (source 'admin') sends nothing.
		add_action( 'titancart_customer_profile_updated', [ NotificationManager::class, 'on_customer_profile_updated' ], 10, 3 );
		// F49 / B33 (S556): customer-group applications and their outcome.
		add_action( 'titancart_customer_group_requested',      [ NotificationManager::class, 'on_group_requested' ], 10, 2 );
		add_action( 'titancart_customer_group_status_changed', [ NotificationManager::class, 'on_group_status_changed' ], 10, 4 );

		// REST surface for the SPA bell.
		add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
	}

	public static function register_routes(): void {
		( new NotificationsController() )->register_routes();
	}
}
