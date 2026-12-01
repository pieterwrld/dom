<?php
/**
 * Voorraad pas afschrijven als een bestelling is afgerond.
 *
 * Hoe het liep tot 19 november 2026: in het oude thema (ecomus) stond in
 * functions.php deze regel:
 *
 *     add_filter('woocommerce_payment_complete_reduce_order_stock', '__return_false');
 *
 * Die zette de automatische voorraadafschrijving van WooCommerce helemaal uit.
 * Daaronder stond een eigen haak die de voorraad alsnog moest verminderen bij
 * "Afgerond", maar die gebruikte $product->reduce_stock(): een methode die in
 * WooCommerce 3.0 is vervallen en in versie 10 niets meer doet. Gevolg: geen
 * enkele bestelling raakte de voorraad, ook de afgeronde niet. De aantallen in
 * de winkel waren dus volledig handwerk.
 *
 * Bij het activeren van dit thema verdween die filter, en sindsdien doet
 * WooCommerce weer wat het standaard doet: afschrijven zodra een bestelling
 * "In behandeling" wordt. Bij een WhatsApp-bestelling is dat binnen een
 * minuut, terwijl er dan nog niets betaald of verstuurd is.
 *
 * Hieronder staat de bedoeling van het oude thema, maar dan werkend: de
 * voorraad beweegt alleen bij "Afgerond". WooCommerce houdt zelf bij of een
 * bestelling al is afgeschreven (_order_stock_reduced), dus dubbel afschrijven
 * kan niet, en bij annuleren of terugbetalen komt de voorraad vanzelf terug.
 */

defined('ABSPATH') || exit;

/**
 * De poort waar WooCommerce langs moet om voorraad af te schrijven.
 *
 * Deze filter zit in wc_maybe_reduce_stock_levels(), dat hangt aan
 * payment_complete en aan de statussen in behandeling, in de wacht en
 * afgerond. Alleen bij afgerond laten we hem door.
 */
add_filter('woocommerce_payment_complete_reduce_order_stock', function ($mag, $order_id) {
    if (!$mag) {
        // WooCommerce zegt zelf al nee (meestal: al afgeschreven).
        return $mag;
    }
    $order = wc_get_order($order_id);
    if (!$order) {
        return $mag;
    }
    return $order->has_status('completed');
}, 10, 2);

/* ===================================================================
 *  Herstel van wat er tussen 19 november en nu is afgeschreven
 * =================================================================== */

/** Vanaf wanneer de ongewenste afschrijvingen begonnen. */
const DOM_VOORRAAD_VANAF = '2026-11-19';

/**
 * Bestellingen die voorraad hebben afgeschreven terwijl ze nog niet afgerond
 * zijn. Dat zijn precies de gevallen die onder de oude werkwijze niets met de
 * voorraad hadden moeten doen.
 *
 * @return int[]
 */
function dom_voorraad_te_herstellen() {
    $ids = wc_get_orders([
        'status'       => ['processing', 'on-hold'],
        'date_created' => '>=' . DOM_VOORRAAD_VANAF,
        'limit'        => -1,
        'return'       => 'ids',
        'orderby'      => 'date',
        'order'        => 'ASC',
    ]);

    $uit = [];
    foreach ($ids as $id) {
        $order = wc_get_order($id);
        if ($order && $order->get_data_store()->get_stock_reduced($id)) {
            $uit[] = (int) $id;
        }
    }
    return $uit;
}

/**
 * Wat er per bestelling teruggezet zou worden.
 *
 * WooCommerce legt op elke orderregel vast hoeveel er is afgeschreven
 * (_reduced_stock), dus we hoeven niets te schatten.
 */
function dom_voorraad_rapport(array $order_ids) {
    $rijen = 0;
    $stuks = 0;
    $orders = [];

    foreach ($order_ids as $id) {
        $order = wc_get_order($id);
        if (!$order) {
            continue;
        }
        $regels = [];
        foreach ($order->get_items() as $item) {
            $aantal = (int) $item->get_meta('_reduced_stock', true);
            if ($aantal <= 0) {
                continue;
            }
            $product = $item->get_product();
            $nu = ($product && $product->managing_stock()) ? $product->get_stock_quantity() : null;
            $regels[] = [
                'product_id' => $product ? $product->get_id() : 0,
                'naam'       => $item->get_name(),
                'terug'      => $aantal,
                'voorraad_nu'    => $nu,
                'voorraad_straks' => $nu === null ? null : $nu + $aantal,
            ];
            $rijen++;
            $stuks += $aantal;
        }
        if ($regels) {
            $orders[] = [
                'id'      => (int) $id,
                'nummer'  => $order->get_order_number(),
                'datum'   => $order->get_date_created() ? $order->get_date_created()->date('Y-m-d H:i') : '',
                'status'  => $order->get_status(),
                'totaal'  => $order->get_total(),
                'regels'  => $regels,
            ];
        }
    }

    return ['orders' => $orders, 'regels' => $rijen, 'stuks' => $stuks];
}

add_action('rest_api_init', function () {
    register_rest_route('dom/v1', '/voorraad-herstel', [
        'methods'             => 'POST',
        'callback'            => 'dom_voorraad_herstel_rest',
        'permission_callback' => function () {
            return current_user_can('manage_woocommerce') || current_user_can('manage_options');
        },
        'args' => [
            // 'rapport' rekent alleen door, 'uitvoeren' zet de voorraad terug.
            'actie' => ['type' => 'string', 'default' => 'rapport'],
        ],
    ]);
});

function dom_voorraad_herstel_rest(WP_REST_Request $request) {
    if (!function_exists('wc_get_orders')) {
        return new WP_REST_Response(['ok' => false, 'fout' => 'WooCommerce is niet actief'], 500);
    }

    @set_time_limit(300);

    $actie = $request->get_param('actie');
    $ids   = dom_voorraad_te_herstellen();
    $plan  = dom_voorraad_rapport($ids);

    if ($actie !== 'uitvoeren') {
        return new WP_REST_Response(['ok' => true, 'actie' => 'rapport'] + $plan, 200);
    }

    $gedaan = 0;
    foreach ($ids as $id) {
        // De eigen ongedaanmaking van WooCommerce: zet per regel terug wat er
        // is afgeschreven, wist de vlag en schrijft het in de ordernotities.
        wc_maybe_increase_stock_levels($id);
        $order = wc_get_order($id);
        if ($order) {
            $order->add_order_note(
                __('Voorraad teruggezet: deze bestelling had bij "In behandeling" al afgeschreven. Vanaf nu gaat de voorraad er pas af bij "Afgerond".', 'dom-theme')
            );
            $gedaan++;
        }
    }

    return new WP_REST_Response(['ok' => true, 'actie' => 'uitvoeren', 'orders_hersteld' => $gedaan] + $plan, 200);
}
