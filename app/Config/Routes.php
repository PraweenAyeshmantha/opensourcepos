<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->setDefaultController('Login');

$routes->get('/', 'Login::index');
$routes->match(['get', 'post'], 'security', 'AccountSecurity::index');
$routes->get('login', 'Login::index');
$routes->post('login', 'Login::index');
$routes->get('offline_sales/worker', static fn () => \App\Libraries\OfflineWorker::response());
$routes->post('migrate', 'Login::migrate');

$routes->get('ai_chat', 'Ai_chat::getIndex');
$routes->post('ai_chat/send', 'Ai_chat::postSend');
$routes->post('ai_chat/feedback', 'Ai_chat::postFeedback');
$routes->get('ai_chat/usage', 'Ai_chat::getUsage');

// CodeIgniter 4.7.5+ refuses auto-routing to any controller that also has
// defined routes, so every URL these controllers serve must be listed here.
$routes->add('no_access/index/(:segment)', 'No_access::getIndex/$1');
$routes->add('no_access/index/(:segment)/(:segment)', 'No_access::getIndex/$1/$2');
$routes->get('no_access/(:segment)', 'No_access::getIndex/$1');
$routes->get('no_access/(:segment)/(:segment)', 'No_access::getIndex/$1/$2');

$routes->get('reports', 'Reports::getIndex');
$routes->get('reports/index', 'Reports::getIndex');
$routes->get('reports/get_detailed_sales_row/(:segment)', 'Reports::getGet_detailed_sales_row/$1');
$routes->get('reports/get_detailed_receivings_row/(:segment)', 'Reports::getGet_detailed_receivings_row/$1');

$routes->add('reports/summary_(:any)/(:any)/(:any)', 'Reports::Summary_$1/$2/$3/$4');
$routes->add('reports/summary_expenses_categories', 'Reports::date_input_only');
$routes->add('reports/summary_payments', 'Reports::date_input_only');
$routes->add('reports/summary_discounts', 'Reports::summary_discounts_input');
$routes->add('reports/summary_(:any)', 'Reports::date_input');

$routes->add('reports/graphical_(:any)/(:any)/(:any)', 'Reports::Graphical_$1/$2/$3/$4');
$routes->add('reports/graphical_summary_expenses_categories', 'Reports::date_input_only');
$routes->add('reports/graphical_summary_discounts', 'Reports::summary_discounts_input');
$routes->add('reports/graphical_(:any)', 'Reports::date_input');

$routes->add('reports/inventory_(:any)/(:any)', 'Reports::Inventory_$1/$2');
$routes->add('reports/inventory_low', 'Reports::inventory_low');
$routes->add('reports/inventory_summary', 'Reports::inventory_summary_input');
$routes->add('reports/inventory_summary/(:any)/(:any)/(:any)', 'Reports::inventory_summary/$1/$2/$3');

$routes->get('reports/detailed_approvals', 'Reports::date_input_only');
$routes->get('reports/detailed_approvals/(:segment)/(:segment)', 'Reports::detailedApprovals/$1/$2');
$routes->get('reports/detailed_approvals/(:segment)/(:segment)/(:any)', 'Reports::detailedApprovals/$1/$2');
$routes->get('reports/detailed_loyalty', 'Reports::detailedLoyalty');
$routes->add('reports/detailed_item_sales', 'Reports::dateInputItemSales');
$routes->add('reports/detailed_item_sales/(:segment)/(:segment)/(:segment)/(:segment)/(:segment)', 'Reports::detailedItemSales/$1/$2/$3/$4/$5');
$routes->add('reports/detailed_(:any)/(:any)/(:any)/(:any)', 'Reports::Detailed_$1/$2/$3/$4');
$routes->add('reports/detailed_sales', 'Reports::date_input_sales');
$routes->add('reports/detailed_receivings', 'Reports::date_input_recv');

$routes->add('reports/specific_(:any)/(:any)/(:any)/(:any)', 'Reports::Specific_$1/$2/$3/$4');
$routes->add('reports/specific_customers', 'Reports::specific_customer_input');
$routes->add('reports/specific_employees', 'Reports::specific_employee_input');
$routes->add('reports/specific_discounts', 'Reports::specific_discount_input');
$routes->add('reports/specific_suppliers', 'Reports::specific_supplier_input');
