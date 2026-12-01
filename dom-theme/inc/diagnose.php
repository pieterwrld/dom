<?php
/**
 * Tijdelijk: alleen-lezen diagnose van de voorraadafhandeling.
 *
 * Zoekt uit waarom bestellingen voor 19 november geen voorraad afschreven en
 * daarna wel. Leest alleen; schrijft niets. Weghalen zodra het antwoord er is.
 */

defined('ABSPATH') || exit;

add_action('rest_api_init', function () {
    register_rest_route('dom/v1', '/diagnose-voorraad', [
        'methods'             => 'GET',
        'callback'            => 'dom_diagnose_voorraad',
        'permission_callback' => function () {
            return current_user_can('manage_woocommerce') || current_user_can('manage_options');
        },
    ]);
});

/** Welke functies hangen aan een haak? */
function dom_diag_haken($haak) {
    global $wp_filter;
    $uit = [];
    if (empty($wp_filter[$haak])) {
        return $uit;
    }
    foreach ($wp_filter[$haak]->callbacks as $prio => $rij) {
        foreach ($rij as $cb) {
            $f = $cb['function'];
            if (is_string($f)) {
                $naam = $f;
            } elseif (is_array($f)) {
                $naam = (is_object($f[0]) ? get_class($f[0]) : (string) $f[0]) . '::' . $f[1];
            } elseif ($f instanceof Closure) {
                try {
                    $r = new ReflectionFunction($f);
                    $naam = 'Closure ' . str_replace(ABSPATH, '', $r->getFileName()) . ':' . $r->getStartLine();
                } catch (Exception $e) {
                    $naam = 'Closure';
                }
            } else {
                $naam = 'onbekend';
            }
            $uit[] = $prio . ' ' . $naam;
        }
    }
    return $uit;
}

/** Zoek een tekst in de php-bestanden onder een map. */
function dom_diag_zoek($map, array $naalden, $max_diepte = 4) {
    $treffers = [];
    if (!is_dir($map)) {
        return ['(map bestaat niet: ' . $map . ')'];
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($map, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    $it->setMaxDepth($max_diepte);
    foreach ($it as $pad => $info) {
        if (!$info->isFile() || substr($pad, -4) !== '.php') {
            continue;
        }
        if ($info->getSize() > 2000000) {
            continue;
        }
        $inhoud = @file_get_contents($pad);
        if ($inhoud === false) {
            continue;
        }
        foreach ($naalden as $naald) {
            if (strpos($inhoud, $naald) !== false) {
                $regel = 0;
                foreach (explode("\n", $inhoud) as $i => $r) {
                    if (strpos($r, $naald) !== false) { $regel = $i + 1; break; }
                }
                $treffers[] = str_replace(ABSPATH, '', $pad) . ':' . $regel . '  [' . $naald . ']';
            }
        }
        if (count($treffers) > 120) {
            $treffers[] = '... afgekapt';
            return $treffers;
        }
    }
    return $treffers;
}

function dom_diagnose_voorraad(WP_REST_Request $r) {
    $naalden = [
        'woocommerce_can_reduce_order_stock',
        'wc_maybe_reduce_stock_levels',
        'woocommerce_payment_complete_reduce_order_stock',
        'woocommerce_prevent_adjust_line_item_product_stock',
        'woocommerce_order_item_quantity',
    ];

    $themes  = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR . '/themes' : '';
    $plugins = defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : '';

    $thema_mappen = [];
    if ($themes && is_dir($themes)) {
        foreach (scandir($themes) as $m) {
            if ($m !== '.' && $m !== '..' && is_dir($themes . '/' . $m)) {
                $thema_mappen[] = $m;
            }
        }
    }

    $snippets = [];
    $posts = get_posts([
        'post_type'      => ['wpcode', 'wpcode_snippet'],
        'post_status'    => 'any',
        'posts_per_page' => 50,
    ]);
    foreach ($posts as $p) {
        $code = (string) $p->post_content;
        $raak = [];
        foreach (array_merge($naalden, ['set_stock', 'manage_stock', 'reduce_stock']) as $n) {
            if (strpos($code, $n) !== false) { $raak[] = $n; }
        }
        $snippets[] = [
            'titel'  => $p->post_title,
            'status' => $p->post_status,
            'raakt_voorraad' => $raak,
        ];
    }

    // De regel in het oude thema die de voorraadafhandeling uitzette.
    $oud_thema = [];
    $pad = WP_CONTENT_DIR . '/themes/ecomus/functions.php';
    if (is_readable($pad)) {
        $regels = file($pad);
        foreach ($regels as $i => $regel) {
            if ($i < 70) {
                $oud_thema[] = ($i + 1) . ': ' . rtrim($regel);
            }
        }
    } else {
        $oud_thema[] = '(niet leesbaar: ' . $pad . ')';
    }

    return new WP_REST_Response([
        'ok' => true,
        'ecomus_functions_kop' => $oud_thema,
        'opties' => [
            'woocommerce_manage_stock'        => get_option('woocommerce_manage_stock'),
            'woocommerce_hold_stock_minutes'  => get_option('woocommerce_hold_stock_minutes'),
            'woocommerce_notify_no_stock_amount' => get_option('woocommerce_notify_no_stock_amount'),
            'woocommerce_hide_out_of_stock_items' => get_option('woocommerce_hide_out_of_stock_items'),
            'template'                        => get_option('template'),
            'stylesheet'                      => get_option('stylesheet'),
        ],
        'haken' => [
            'woocommerce_can_reduce_order_stock'    => dom_diag_haken('woocommerce_can_reduce_order_stock'),
            'woocommerce_order_status_processing'   => dom_diag_haken('woocommerce_order_status_processing'),
            'woocommerce_order_status_completed'    => dom_diag_haken('woocommerce_order_status_completed'),
            'woocommerce_order_status_cancelled'    => dom_diag_haken('woocommerce_order_status_cancelled'),
            'woocommerce_payment_complete'          => dom_diag_haken('woocommerce_payment_complete'),
            'woocommerce_order_item_quantity'       => dom_diag_haken('woocommerce_order_item_quantity'),
        ],
        'themamappen'   => $thema_mappen,
        'treffers_themas'  => $themes ? dom_diag_zoek($themes, $naalden, 3) : [],
        'treffers_plugins' => $plugins ? dom_diag_zoek($plugins, ['woocommerce_can_reduce_order_stock', 'woocommerce_prevent_adjust_line_item_product_stock'], 3) : [],
        'wpcode_snippets'  => $snippets,
    ], 200);
}
