<?php
/**
 * Customers\CustomerRepository — namespace compatibility alias.
 *
 * The test suite references TitanCart\Modules\Customers\CustomerRepository.
 * The canonical class lives in TitanCart\Modules\Accounts\CustomerRepository.
 * This subclass bridges the namespace difference.
 *
 * @package TitanCart\Modules\Customers
 */

namespace TitanCart\Modules\Customers;

use TitanCart\Modules\Accounts\CustomerRepository as BaseCustomerRepository;

defined( 'ABSPATH' ) || exit;

class CustomerRepository extends BaseCustomerRepository {}
