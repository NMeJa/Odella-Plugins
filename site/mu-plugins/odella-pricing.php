<?php
/**
 * Plugin Name: Odella Pricing Guards (MU)
 * Description: Hides published products that have no GEL price or no featured image, keeps newly unpriced products as drafts, and fills EUR/USD zone prices from the National Bank of Georgia unless a manual zone price is entered. Pricing & Rates can add a fee and change the rounding.
 * Version: 1.0.1
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Base GEL price: simple/external use their own regular price, a variable
 * product needs one priced variation, and a grouped product has no price of its own.
 */
function odella_product_has_price( WC_Product $product ): bool {
    $type = $product->get_type();
    if ( 'grouped' === $type ) {
        return true;
    }
    if ( 'variable' === $type ) {
        foreach ( $product->get_children() as $child_id ) {
            $child = wc_get_product( $child_id );
            if ( $child instanceof WC_Product && '' !== (string) $child->get_regular_price() ) {
                return true;
            }
        }
        return false;
    }
    return '' !== (string) $product->get_regular_price();
}

/**
 * Featured image is the product's main image. A missing attachment does not count.
 */
function odella_product_has_featured_image( WC_Product $product ): bool {
    $image_id = (int) $product->get_image_id();
    return $image_id > 0 && wp_attachment_is_image( $image_id );
}

/**
 * Hide a published product with no GEL price or no featured image, or undo a
 * hide this plugin applied once both exist. Terms the owner set themselves
 * are left in place. Price and image are tracked separately, so fixing one
 * does not reveal a product that still lacks the other.
 */
function odella_sync_unpriced_visibility( int $product_id ): void {
    if ( $product_id <= 0 || ! taxonomy_exists( 'product_visibility' ) ) {
        return;
    }
    $post = get_post( $product_id );
    if ( ! $post || 'product' !== $post->post_type ) {
        return;
    }
    $product = wc_get_product( $product_id );
    if ( ! $product instanceof WC_Product ) {
        return;
    }

    $has_price  = odella_product_has_price( $product );
    $has_image  = odella_product_has_featured_image( $product );
    $price_flag = (bool) get_post_meta( $product_id, '_odella_auto_hidden', true );
    $image_flag = (bool) get_post_meta( $product_id, '_odella_auto_hidden_image', true );
    $managed    = array( 'exclude-from-catalog', 'exclude-from-search' );
    $hide       = 'publish' === $post->post_status && ( ! $has_price || ! $has_image );

    if ( $hide ) {
        if ( ! $price_flag && ! $image_flag ) {
            $current = wp_get_object_terms( $product_id, 'product_visibility', array( 'fields' => 'slugs' ) );
            if ( is_wp_error( $current ) || ! is_array( $current ) ) {
                $current = array();
            }
            $to_add = array_values( array_diff( $managed, $current ) );
            // Both terms already present means the owner hid it. Do not claim the hide.
            if ( ! $to_add ) {
                wc_delete_product_transients( $product_id );
                return;
            }
            wp_set_object_terms( $product_id, $to_add, 'product_visibility', true );
            update_post_meta( $product_id, '_odella_auto_hidden_terms', wp_json_encode( $to_add ) );
        }
        if ( $has_price ) {
            delete_post_meta( $product_id, '_odella_auto_hidden' );
        } else {
            update_post_meta( $product_id, '_odella_auto_hidden', '1' );
        }
        if ( $has_image ) {
            delete_post_meta( $product_id, '_odella_auto_hidden_image' );
        } else {
            update_post_meta( $product_id, '_odella_auto_hidden_image', '1' );
        }
    } elseif ( $has_price && $has_image && ( $price_flag || $image_flag ) ) {
        $raw   = get_post_meta( $product_id, '_odella_auto_hidden_terms', true );
        $added = is_string( $raw ) ? json_decode( $raw, true ) : array();
        if ( ! is_array( $added ) ) {
            $added = array();
        }
        $added = array_values( array_intersect( $added, $managed ) );
        if ( $added ) {
            wp_remove_object_terms( $product_id, $added, 'product_visibility' );
        }
        delete_post_meta( $product_id, '_odella_auto_hidden' );
        delete_post_meta( $product_id, '_odella_auto_hidden_image' );
        delete_post_meta( $product_id, '_odella_auto_hidden_terms' );
    }

    wc_delete_product_transients( $product_id );
}

/**
 * Product IDs whose price or status changed during this request.
 *
 * @param int  $product_id Collect this ID, or 0 to leave the queue unchanged.
 * @param bool $take       Return the queued IDs and clear the queue.
 * @return int[]
 */
function odella_pricing_queue( int $product_id = 0, bool $take = false ): array {
    static $ids = array();
    if ( $take ) {
        $out = array_map( 'intval', array_keys( $ids ) );
        $ids = array();
        return $out;
    }
    if ( $product_id > 0 ) {
        $ids[ $product_id ] = true;
    }
    return array_map( 'intval', array_keys( $ids ) );
}

/**
 * True while this plugin is writing a product, so those writes are not processed again.
 */
function odella_pricing_recursion( $value = null ): bool {
    static $flag = false;
    if ( is_bool( $value ) ) {
        $flag = $value;
    }
    return $flag;
}

/**
 * Queue a product. Variation writes are tracked on the parent.
 */
function odella_pricing_collect( int $post_id ): void {
    if ( $post_id <= 0 || odella_pricing_recursion() ) {
        return;
    }
    $post = get_post( $post_id );
    if ( ! $post ) {
        return;
    }
    if ( 'product_variation' === $post->post_type ) {
        $post_id = (int) $post->post_parent;
    } elseif ( 'product' !== $post->post_type ) {
        return;
    }
    if ( $post_id > 0 ) {
        odella_pricing_queue( $post_id );
    }
}

/**
 * WooCommerce leaves `_price` empty when only `_regular_price` was written.
 * A plain save() does not fill it, because WooCommerce rewrites `_price`
 * only when the regular or sale price prop changed in this request.
 */
function odella_pricing_rebuild_price_if_needed( int $product_id ): void {
    $regular = get_post_meta( $product_id, '_regular_price', true );
    $price   = get_post_meta( $product_id, '_price', true );
    if ( '' === (string) $regular || '' !== (string) $price ) {
        return;
    }
    $product = wc_get_product( $product_id );
    if ( ! $product instanceof WC_Product ) {
        return;
    }
    $sale   = (string) $product->get_sale_price( 'edit' );
    $active = ( '' !== $sale && (float) $sale < (float) $regular ) ? $sale : (string) $regular;
    odella_pricing_recursion( true );
    try {
        $product->set_price( $active );
        $product->save();
        if ( '' === (string) get_post_meta( $product_id, '_price', true ) ) {
            update_post_meta( $product_id, '_price', $active );
        }
    } finally {
        odella_pricing_recursion( false );
    }
}

/**
 * Fill `_price` once for products that already have a regular price and an
 * empty active price. Later edits are handled on shutdown.
 */
function odella_pricing_repair_active_prices_once(): void {
    if ( get_option( 'odella_price_active_repair_v2' ) === '1' ) {
        return;
    }
    if ( ! function_exists( 'wc_get_product' ) ) {
        return;
    }
    $ids = get_posts(
        array(
            'post_type'              => 'product',
            'post_status'            => array( 'publish', 'draft', 'private' ),
            'posts_per_page'         => -1,
            'fields'                 => 'ids',
            'suppress_filters'       => true,
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        )
    );
    foreach ( $ids as $product_id ) {
        odella_pricing_rebuild_price_if_needed( (int) $product_id );
    }
    if ( function_exists( 'nmj_product_index_build_all' ) ) {
        nmj_product_index_build_all();
    }
    update_option( 'odella_price_active_repair_v2', '1', false );
}

add_action( 'admin_init', 'odella_pricing_repair_active_prices_once' );

/**
 * A product published with no price in this request goes back to Draft.
 * Products already marked `_odella_auto_hidden` are the legacy unpriced
 * catalog and stay published.
 */
function odella_pricing_keep_unpriced_as_draft( int $product_id ): void {
    $post = get_post( $product_id );
    if ( ! $post || 'product' !== $post->post_type || 'publish' !== $post->post_status ) {
        return;
    }
    if ( get_post_meta( $product_id, '_odella_auto_hidden', true ) ) {
        return;
    }
    $product = wc_get_product( $product_id );
    if ( ! $product instanceof WC_Product || odella_product_has_price( $product ) ) {
        return;
    }

    odella_pricing_recursion( true );
    try {
        $result = wp_update_post(
            array(
                'ID'          => $product_id,
                'post_status' => 'draft',
            ),
            true
        );
    } finally {
        odella_pricing_recursion( false );
    }
    if ( is_wp_error( $result ) || ! $result ) {
        return;
    }

    $user_id = (int) get_current_user_id();
    if ( $user_id <= 0 ) {
        return;
    }
    $key = 'odella_unpriced_drafted_' . $user_id;
    $ids = get_transient( $key );
    if ( ! is_array( $ids ) ) {
        $ids = array();
    }
    $ids[] = $product_id;
    set_transient( $key, array_values( array_unique( array_map( 'intval', $ids ) ) ), DAY_IN_SECONDS );
}

/**
 * Yellow notice on every wp-admin screen. One view, then the transient is gone.
 */
function odella_pricing_admin_notice(): void {
    $user_id = (int) get_current_user_id();
    if ( $user_id <= 0 ) {
        return;
    }
    $key = 'odella_unpriced_drafted_' . $user_id;
    $ids = get_transient( $key );
    if ( ! is_array( $ids ) || ! $ids ) {
        return;
    }
    delete_transient( $key );

    $label = 0 === strpos( (string) get_user_locale(), 'ka' )
        ? 'შენახულია მონახაზად, რადგან ფასი არ აქვს:'
        : 'Kept as Draft because they have no price:';

    $links = array();
    foreach ( $ids as $id ) {
        $id    = (int) $id;
        $title = get_the_title( $id );
        if ( ! is_string( $title ) || '' === $title ) {
            $title = '#' . $id;
        }
        $text = $title . ' (' . $id . ')';
        $url  = get_edit_post_link( $id, 'raw' );
        if ( $url ) {
            $links[] = '<a href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a>';
        } else {
            $links[] = esc_html( $text );
        }
    }
    if ( ! $links ) {
        return;
    }

    echo '<div class="notice notice-warning"><p>' . esc_html( $label ) . ' ' . implode( ', ', $links ) . '</p></div>';
}

/**
 * Apply queued visibility changes once, after every writer in the request
 * (product screen, CRUD, direct post meta, Sheet Editor) has finished.
 */
function odella_pricing_on_shutdown(): void {
    static $running = false;
    if ( $running || ! function_exists( 'wc_get_product' ) ) {
        return;
    }
    $running = true;
    $guard   = 0;
    while ( $guard < 5 ) {
        $ids = odella_pricing_queue( 0, true );
        if ( ! $ids ) {
            break;
        }
        foreach ( $ids as $product_id ) {
            odella_pricing_rebuild_price_if_needed( $product_id );
            odella_pricing_keep_unpriced_as_draft( $product_id );
            odella_sync_unpriced_visibility( $product_id );
            odella_pricing_sync_zone_prices( $product_id );
        }
        $guard++;
    }
    $running = false;
}

/**
 * One-time (and re-runnable) pass over every published product.
 */
function odella_pricing_backfill(): void {
    $ids = get_posts(
        array(
            'post_type'              => 'product',
            'post_status'            => 'publish',
            'posts_per_page'         => -1,
            'fields'                 => 'ids',
            'orderby'                => 'ID',
            'order'                  => 'ASC',
            'suppress_filters'       => true,
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        )
    );

    $hidden         = 0;
    $restored       = 0;
    $image_hidden   = 0;
    $image_restored = 0;
    foreach ( $ids as $product_id ) {
        $product_id   = (int) $product_id;
        $before       = (bool) get_post_meta( $product_id, '_odella_auto_hidden', true );
        $before_image = (bool) get_post_meta( $product_id, '_odella_auto_hidden_image', true );
        odella_sync_unpriced_visibility( $product_id );
        $after       = (bool) get_post_meta( $product_id, '_odella_auto_hidden', true );
        $after_image = (bool) get_post_meta( $product_id, '_odella_auto_hidden_image', true );
        if ( ! $before && $after ) {
            $hidden++;
        } elseif ( $before && ! $after ) {
            $restored++;
        }
        if ( ! $before_image && $after_image ) {
            $image_hidden++;
        } elseif ( $before_image && ! $after_image ) {
            $image_restored++;
        }
    }

    echo 'hidden=' . $hidden . ' restored=' . $restored . ' image_hidden=' . $image_hidden . ' image_restored=' . $image_restored . "\n";
}

/**
 * A hidden product's own URL still opens. Ask Rank Math not to index it.
 *
 * @param array<string, string> $robots
 * @return array<string, string>
 */
function odella_pricing_robots( $robots ) {
    if ( ! is_array( $robots ) || ! is_singular( 'product' ) ) {
        return $robots;
    }
    $product_id = (int) get_queried_object_id();
    if ( $product_id > 0 && get_post_meta( $product_id, '_odella_auto_hidden', true ) ) {
        $robots['index'] = 'noindex';
    }
    return $robots;
}

add_action(
    'save_post_product',
    static function ( $post_id ) {
        if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
            return;
        }
        odella_pricing_collect( (int) $post_id );
    }
);

add_action(
    'woocommerce_update_product',
    static function ( $product_id ) {
        odella_pricing_collect( (int) $product_id );
    }
);

add_action(
    'woocommerce_new_product',
    static function ( $product_id ) {
        odella_pricing_collect( (int) $product_id );
    }
);

/**
 * Direct update_post_meta / delete_post_meta writes, including Sheet Editor.
 *
 * @param mixed  $meta_id Unused. deleted_post_meta passes an array of IDs.
 * @param int    $post_id
 * @param string $meta_key
 */
function odella_pricing_on_price_meta( $meta_id, $post_id, $meta_key ): void {
    unset( $meta_id );
    $watched = array(
        '_regular_price',
        '_price',
        '_sale_price',
        '_thumbnail_id',
        '_eurozone_regular_price',
        '_eurozone_sale_price',
        '_global_regular_price',
        '_global_sale_price',
    );
    if ( ! in_array( $meta_key, $watched, true ) ) {
        return;
    }
    odella_pricing_collect( (int) $post_id );
}

add_action( 'added_post_meta', 'odella_pricing_on_price_meta', 10, 3 );
add_action( 'updated_post_meta', 'odella_pricing_on_price_meta', 10, 3 );
add_action( 'deleted_post_meta', 'odella_pricing_on_price_meta', 10, 3 );

add_action(
    'vg_sheet_editor/save_rows/after_saving_post',
    static function ( $post_id ) {
        odella_pricing_collect( (int) $post_id );
    }
);

add_action(
    'transition_post_status',
    static function ( $new_status, $old_status, $post ) {
        unset( $new_status, $old_status );
        if ( $post instanceof WP_Post && 'product' === $post->post_type ) {
            odella_pricing_collect( (int) $post->ID );
        }
    },
    10,
    3
);

add_action( 'shutdown', 'odella_pricing_on_shutdown' );
add_action( 'admin_notices', 'odella_pricing_admin_notice' );
add_filter( 'rank_math/frontend/robots', 'odella_pricing_robots' );

/**
 * National Bank of Georgia JSON. The currencies=EUR,USD filter currently returns [],
 * so the same endpoint without that filter is the fallback. Shape is unchanged.
 *
 * @return array<int, mixed>|null
 */
function odella_fetch_nbg_rates() {
    $urls = array(
        'https://nbg.gov.ge/gw/api/ct/monetarypolicy/currencies/en/json/?currencies=EUR,USD',
        'https://nbg.gov.ge/gw/api/ct/monetarypolicy/currencies/en/json',
    );
    $last_code = 0;
    foreach ( $urls as $url ) {
        $response = wp_remote_get( $url, array( 'timeout' => 10 ) );
        if ( is_wp_error( $response ) ) {
            error_log( 'Odella rates: NBG request failed: ' . $response->get_error_message() );
            continue;
        }
        $last_code = (int) wp_remote_retrieve_response_code( $response );
        $body      = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( 200 !== $last_code || ! is_array( $body ) || empty( $body[0]['currencies'] ) || ! is_array( $body[0]['currencies'] ) ) {
            continue;
        }
        $codes = array();
        foreach ( $body[0]['currencies'] as $row ) {
            if ( is_array( $row ) && isset( $row['code'] ) ) {
                $codes[] = (string) $row['code'];
            }
        }
        if ( in_array( 'EUR', $codes, true ) && in_array( 'USD', $codes, true ) ) {
            return $body;
        }
    }
    error_log( 'Odella rates: NBG response was not usable JSON (HTTP ' . $last_code . ').' );
    return null;
}

/**
 * National Bank of Georgia: GEL per 1 foreign unit. Zone rate is foreign units per 1 GEL.
 */
function odella_update_zone_rates(): void {
    $body = odella_fetch_nbg_rates();
    if ( ! is_array( $body ) ) {
        return;
    }

    $by_code = array();
    foreach ( $body[0]['currencies'] as $row ) {
        if ( is_array( $row ) && isset( $row['code'] ) ) {
            $by_code[ (string) $row['code'] ] = $row;
        }
    }

    $regions = get_option( 'wc_price_based_country_regions' );
    if ( ! is_array( $regions ) ) {
        error_log( 'Odella rates: wc_price_based_country_regions is missing.' );
        return;
    }

    $map     = array(
        'eurozone' => 'EUR',
        'global'   => 'USD',
    );
    $applied  = array();
    $changed  = false;
    $accepted = false;
    foreach ( $map as $zone_id => $currency ) {
        if ( empty( $regions[ $zone_id ] ) || ! is_array( $regions[ $zone_id ] ) ) {
            error_log( 'Odella rates: zone ' . $zone_id . ' is missing; left unchanged.' );
            continue;
        }
        $row = isset( $by_code[ $currency ] ) ? $by_code[ $currency ] : null;
        if ( ! is_array( $row ) || ! isset( $row['rate'], $row['quantity'] ) || ! is_numeric( $row['rate'] ) || ! is_numeric( $row['quantity'] ) ) {
            error_log( 'Odella rates: no usable ' . $currency . ' rate; left ' . $zone_id . ' unchanged.' );
            $applied[ $currency ] = isset( $regions[ $zone_id ]['exchange_rate'] ) ? $regions[ $zone_id ]['exchange_rate'] : '';
            continue;
        }
        $gel_per_unit = (float) $row['rate'];
        $quantity     = (float) $row['quantity'];
        if ( $gel_per_unit <= 0 || $quantity <= 0 ) {
            error_log( 'Odella rates: ' . $currency . ' rate or quantity was not positive; left ' . $zone_id . ' unchanged.' );
            $applied[ $currency ] = $regions[ $zone_id ]['exchange_rate'];
            continue;
        }
        $new = round( $quantity / $gel_per_unit, 6 );
        $old = isset( $regions[ $zone_id ]['exchange_rate'] ) ? (float) $regions[ $zone_id ]['exchange_rate'] : 0.0;
        $sane = $new >= 0.15 && $new <= 0.80;
        if ( $sane && abs( $old - 1.0 ) >= 0.0000001 ) {
            $sane = $new >= ( $old * 0.9 ) && $new <= ( $old * 1.1 );
        }
        if ( ! $sane ) {
            error_log( 'Odella rates: rejected ' . $currency . ' rate ' . $new . ' (stored ' . $old . '); left ' . $zone_id . ' unchanged.' );
            $applied[ $currency ] = $regions[ $zone_id ]['exchange_rate'];
            continue;
        }
        $stored = sprintf( '%.6F', $new );
        $accepted = true;
        if ( (string) $regions[ $zone_id ]['exchange_rate'] !== $stored ) {
            $regions[ $zone_id ]['exchange_rate'] = $stored;
            $changed = true;
        }
        $applied[ $currency ] = $stored;
    }

    if ( $changed ) {
        update_option( 'wc_price_based_country_regions', $regions );
        if ( function_exists( 'wc_delete_product_transients' ) ) {
            wc_delete_product_transients();
        }
        if ( class_exists( 'WCPBC_Product_Meta_Data' ) ) {
            WCPBC_Product_Meta_Data::delete_product_transients();
        }
        if ( class_exists( 'WCPBC_Cache_Plugins_Helper' ) ) {
            WCPBC_Cache_Plugins_Helper::flush_cache();
        }
        do_action( 'litespeed_purge_all' );
    }
    if ( ! $accepted || ! isset( $applied['EUR'], $applied['USD'] ) ) {
        return;
    }
    update_option(
        'odella_rates_last',
        array(
            'date' => isset( $body[0]['date'] ) ? (string) $body[0]['date'] : '',
            'EUR'  => $applied['EUR'],
            'USD'  => $applied['USD'],
        )
    );
}

/**
 * 03:30 Asia/Tbilisi. WP-Cron runs on traffic, which is enough for a daily job.
 */
/**
 * @param array<string, array{interval: int, display: string}> $schedules
 * @return array<string, array{interval: int, display: string}>
 */
function odella_pricing_cron_schedules( $schedules ) {
    if ( ! is_array( $schedules ) ) {
        $schedules = array();
    }
    $hours = (int) odella_pricing_settings()['interval_hours'];
    if ( $hours === 24 ) {
        return $schedules;
    }
    $key = 'odella_every_' . $hours . '_hours';
    $schedules[ $key ] = array(
        'interval' => $hours * HOUR_IN_SECONDS,
        'display'  => 'Every ' . $hours . ' hours (Odella rates)',
    );
    return $schedules;
}

function odella_pricing_reschedule_rates(): void {
    if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
        wp_clear_scheduled_hook( 'odella_daily_rates' );
    }
    $hours = (int) odella_pricing_settings()['interval_hours'];
    if ( 24 !== $hours ) {
        wp_schedule_event( time() + ( $hours * HOUR_IN_SECONDS ), 'odella_every_' . $hours . '_hours', 'odella_daily_rates' );
        return;
    }
    try {
        $tz = new DateTimeZone( 'Asia/Tbilisi' );
    } catch ( Exception $e ) {
        error_log( 'Odella rates: Asia/Tbilisi timezone is unavailable.' );
        return;
    }
    $now  = new DateTime( 'now', $tz );
    $next = new DateTime( 'today 03:30', $tz );
    if ( $next <= $now ) {
        $next->modify( '+1 day' );
    }
    wp_schedule_event( $next->getTimestamp(), 'daily', 'odella_daily_rates' );
}

function odella_pricing_schedule_rates(): void {
    $hours = (int) odella_pricing_settings()['interval_hours'];
    $want  = 24 === $hours ? 'daily' : 'odella_every_' . $hours . '_hours';
    $event = function_exists( 'wp_get_scheduled_event' ) ? wp_get_scheduled_event( 'odella_daily_rates' ) : null;
    if ( is_object( $event ) && isset( $event->schedule ) && $event->schedule === $want ) {
        return;
    }
    odella_pricing_reschedule_rates();
}

/**
 * A typed zone regular price is manual. An empty one converts from GEL.
 * Variable parents also sync their variations, because variation saves are queued on the parent.
 */
function odella_pricing_sync_zone_prices( int $product_id ): void {
    if ( $product_id <= 0 || ! class_exists( 'WCPBC_Pricing_Zones' ) ) {
        return;
    }
    $ids     = array( $product_id );
    $product = wc_get_product( $product_id );
    if ( $product instanceof WC_Product && $product->is_type( 'variable' ) ) {
        foreach ( $product->get_children() as $child_id ) {
            $ids[] = (int) $child_id;
        }
    }

    odella_pricing_recursion( true );
    try {
        foreach ( array_unique( $ids ) as $id ) {
            foreach ( array( 'eurozone', 'global' ) as $zone_id ) {
                odella_pricing_sync_one_zone( (int) $id, $zone_id );
            }
        }
    } finally {
        odella_pricing_recursion( false );
    }
}

/**
 * Set the zone price method, then the zone `_price` the cart reads.
 */
function odella_pricing_sync_one_zone( int $post_id, string $zone_id ): void {
    $regular = get_post_meta( $post_id, '_' . $zone_id . '_regular_price', true );
    if ( '' !== (string) $regular ) {
        update_post_meta( $post_id, '_' . $zone_id . '_price_method', 'manual' );
        $sale = get_post_meta( $post_id, '_' . $zone_id . '_sale_price', true );
        update_post_meta( $post_id, '_' . $zone_id . '_price', '' !== (string) $sale ? $sale : $regular );
        return;
    }

    update_post_meta( $post_id, '_' . $zone_id . '_price_method', 'exchange_rate' );
    $zone = WCPBC_Pricing_Zones::get_zone( $zone_id );
    if ( ! is_object( $zone ) || ! method_exists( $zone, 'get_post_price' ) ) {
        return;
    }
    if ( method_exists( $zone, 'maybe_cache_flush' ) ) {
        $zone->maybe_cache_flush( 0, $post_id, '_' . $zone_id . '_price_method' );
    }
    $zone->get_post_price( $post_id, '_price' );
}

/**
 * Defaults match the shop as it runs today: bank rate with no fee, round up to a number ending in 9.
 *
 * @return array{interval_hours: int, fee_percent: float, rounding: string, reduce_by: string, round_after_tax: int}
 */
function odella_pricing_settings_defaults(): array {
    return array(
        'interval_hours'  => 24,
        'fee_percent'     => 0.0,
        'rounding'        => 'end_in_9',
        'reduce_by'       => 'off',
        'round_after_tax' => 0,
    );
}

/**
 * @return array{interval_hours: int, fee_percent: float, rounding: string, reduce_by: string, round_after_tax: int}
 */
function odella_pricing_settings( bool $refresh = false ): array {
    static $cached = null;
    if ( $refresh ) {
        $cached = null;
    }
    if ( null !== $cached ) {
        return $cached;
    }
    $defaults = odella_pricing_settings_defaults();
    $stored   = get_option( 'odella_pricing_settings', array() );
    if ( ! is_array( $stored ) ) {
        $stored = array();
    }
    $hours = isset( $stored['interval_hours'] ) ? (int) $stored['interval_hours'] : $defaults['interval_hours'];
    if ( $hours < 1 ) {
        $hours = 1;
    }
    if ( $hours > 168 ) {
        $hours = 168;
    }
    $fee = isset( $stored['fee_percent'] ) && is_numeric( $stored['fee_percent'] ) ? (float) $stored['fee_percent'] : 0.0;
    if ( $fee < 0 ) {
        $fee = 0.0;
    }
    if ( $fee > 100 ) {
        $fee = 100.0;
    }
    $rounding = isset( $stored['rounding'] ) ? (string) $stored['rounding'] : 'end_in_9';
    if ( ! in_array( $rounding, array( 'end_in_9', 'none', 'whole', 'multiple_10' ), true ) ) {
        $rounding = 'end_in_9';
    }
    $reduce = isset( $stored['reduce_by'] ) ? (string) $stored['reduce_by'] : 'off';
    if ( ! in_array( $reduce, array( 'off', '0.01', '1' ), true ) ) {
        $reduce = 'off';
    }
    $cached = array(
        'interval_hours'  => $hours,
        'fee_percent'     => $fee,
        'rounding'        => $rounding,
        'reduce_by'       => $reduce,
        'round_after_tax' => empty( $stored['round_after_tax'] ) ? 0 : 1,
    );
    return $cached;
}

/**
 * @param array<string, mixed> $input
 * @return array<int, string>
 */
function odella_pricing_save_settings( array $input ): array {
    $old  = odella_pricing_settings();
    $fee_raw = isset( $input['fee_percent'] ) ? str_replace( ',', '.', trim( (string) $input['fee_percent'] ) ) : '0';
    $fee_raw = str_replace( ' ', '', $fee_raw );
    $stored  = array(
        'interval_hours'  => isset( $input['interval_hours'] ) ? (int) $input['interval_hours'] : 24,
        'fee_percent'     => is_numeric( $fee_raw ) ? (float) $fee_raw : 0.0,
        'rounding'        => isset( $input['rounding'] ) ? (string) $input['rounding'] : 'end_in_9',
        'reduce_by'       => isset( $input['reduce_by'] ) ? (string) $input['reduce_by'] : 'off',
        'round_after_tax' => empty( $input['round_after_tax'] ) ? 0 : 1,
    );
    update_option( 'odella_pricing_settings', $stored );
    $new      = odella_pricing_settings( true );
    $messages = array( 'Pricing settings saved.' );
    if ( (int) $old['interval_hours'] !== (int) $new['interval_hours'] ) {
        odella_pricing_reschedule_rates();
        $messages[] = 'The rate update schedule was changed.';
    }
    $price_changed = abs( (float) $old['fee_percent'] - (float) $new['fee_percent'] ) > 0.00001
        || $old['rounding'] !== $new['rounding']
        || $old['reduce_by'] !== $new['reduce_by']
        || (int) $old['round_after_tax'] !== (int) $new['round_after_tax'];
    if ( $price_changed ) {
        odella_pricing_clear_display_cache();
        $messages[] = 'Shop cache cleared so calculated EUR and USD prices update.';
    }
    return $messages;
}

/**
 * Fee, then rounding. A zero fee leaves the original value untouched so today's prices stay put.
 *
 * @param mixed $value
 * @param array{interval_hours: int, fee_percent: float, rounding: string, reduce_by: string, round_after_tax: int} $settings
 * @return mixed
 */
function odella_pricing_apply_fee( $value, array $settings ) {
    if ( '' === $value || null === $value || ! is_numeric( $value ) ) {
        return $value;
    }
    $fee = (float) $settings['fee_percent'];
    if ( $fee <= 0 ) {
        return $value;
    }
    return (float) $value * ( 1 + ( $fee / 100 ) );
}

/**
 * @param mixed $value
 * @return string|mixed
 */
function odella_pricing_format_amount( $value ) {
    if ( ! is_numeric( $value ) ) {
        return $value;
    }
    $v = round( (float) $value, 2 );
    if ( abs( $v - round( $v ) ) < 0.00001 ) {
        return (string) (int) round( $v );
    }
    return number_format( $v, 2, '.', '' );
}

/**
 * @param mixed $value
 * @param array{interval_hours: int, fee_percent: float, rounding: string, reduce_by: string, round_after_tax: int} $settings
 * @return mixed
 */
function odella_pricing_apply_rounding( $value, array $settings ) {
    if ( '' === $value || null === $value || ! is_numeric( $value ) ) {
        return $value;
    }
    $v = (float) $value;
    if ( $v <= 0 ) {
        return $value;
    }
    if ( 'end_in_9' === $settings['rounding'] ) {
        return odella_round_up_9( $v );
    }
    if ( 'whole' === $settings['rounding'] ) {
        $v = ceil( $v - 0.0000001 );
    } elseif ( 'multiple_10' === $settings['rounding'] ) {
        $v = ceil( ( $v - 0.0000001 ) / 10 ) * 10;
    }
    if ( 'none' !== $settings['rounding'] && 'off' !== $settings['reduce_by'] ) {
        $v -= (float) $settings['reduce_by'];
    }
    if ( $v <= 0 ) {
        return $value;
    }
    return odella_pricing_format_amount( $v );
}

/**
 * What a shopper would see for a converted amount, after the fee and the rounding.
 *
 * @param mixed $value
 * @return mixed
 */
function odella_pricing_preview_amount( $value ) {
    $settings = odella_pricing_settings();
    $value    = odella_pricing_apply_fee( $value, $settings );
    return odella_pricing_apply_rounding( $value, $settings );
}

function odella_pricing_clear_display_cache(): void {
    if ( function_exists( 'wc_delete_product_transients' ) ) {
        wc_delete_product_transients();
    }
    if ( class_exists( 'WCPBC_Product_Meta_Data' ) ) {
        WCPBC_Product_Meta_Data::delete_product_transients();
    }
    if ( class_exists( 'WCPBC_Cache_Plugins_Helper' ) ) {
        WCPBC_Cache_Plugins_Helper::flush_cache();
    }
    if ( function_exists( 'wp_cache_flush' ) ) {
        wp_cache_flush();
    }
    if ( function_exists( 'do_action' ) ) {
        do_action( 'litespeed_purge_all' );
    }
}

/**
 * @param mixed $product
 */
function odella_pricing_is_foreign_exchange( $product ): bool {
    $zone = odella_pricing_active_zone();
    if ( ! $zone || ! method_exists( $zone, 'get_currency' ) || 'GEL' === $zone->get_currency() ) {
        return false;
    }
    if ( ! is_object( $product ) || ! method_exists( $zone, 'is_exchange_rate_price' ) || ! $zone->is_exchange_rate_price( $product ) ) {
        return false;
    }
    return true;
}

/**
 * Next whole number ending in 9, never below the value. Empty and non-positive values pass through.
 *
 * @param mixed $v
 * @return mixed
 */
function odella_round_up_9( $v ) {
    if ( '' === $v || null === $v || ! is_numeric( $v ) ) {
        return $v;
    }
    $v = (float) $v;
    if ( $v <= 0 ) {
        return $v;
    }
    $whole = ceil( $v );
    return (string) ( ceil( ( $whole + 1 ) / 10 ) * 10 - 1 );
}

/**
 * @return object|false
 */
function odella_pricing_active_zone() {
    if ( ! function_exists( 'wcpbc_the_zone' ) ) {
        return false;
    }
    $zone = wcpbc_the_zone();
    return is_object( $zone ) ? $zone : false;
}

/**
 * Round a converted price. Manual zone prices and GEL prices are left as entered.
 *
 * @param mixed         $value
 * @param WC_Product|mixed $product
 * @return mixed
 */
function odella_pricing_round_foreign_price( $value, $product ) {
    if ( ! odella_pricing_is_foreign_exchange( $product ) ) {
        return $value;
    }
    $settings = odella_pricing_settings();
    if ( (float) $settings['fee_percent'] <= 0 && 'end_in_9' === $settings['rounding'] && empty( $settings['round_after_tax'] ) ) {
        return odella_round_up_9( $value );
    }
    $value = odella_pricing_apply_fee( $value, $settings );
    if ( ! empty( $settings['round_after_tax'] ) ) {
        return $value;
    }
    return odella_pricing_apply_rounding( $value, $settings );
}

/**
 * When "round after tax" is on, the price getters apply the fee only.
 * This filter rounds the tax-inclusive amount the shopper sees.
 *
 * @param mixed $price
 * @param mixed $qty
 * @param mixed $product
 * @return mixed
 */
function odella_pricing_round_including_tax( $price, $qty, $product ) {
    unset( $qty );
    $settings = odella_pricing_settings();
    if ( empty( $settings['round_after_tax'] ) || ! odella_pricing_is_foreign_exchange( $product ) ) {
        return $price;
    }
    return odella_pricing_apply_rounding( $price, $settings );
}

/**
 * Variation price rows pass the variation as the second argument.
 *
 * @param mixed $price
 * @param mixed $variation
 * @param mixed $product
 * @return mixed
 */
function odella_pricing_round_variation_prices( $price, $variation, $product ) {
    unset( $product );
    return odella_pricing_round_foreign_price( $price, $variation );
}

/**
 * Rebuild cached variation prices when the rounding rule or the zone changes.
 *
 * @param array<int, mixed> $hash
 * @param WC_Product        $product
 * @param bool              $for_display
 * @return array<int, mixed>
 */
function odella_pricing_variation_prices_hash( $hash, $product, $for_display ) {
    unset( $product, $for_display );
    if ( ! is_array( $hash ) ) {
        $hash = array();
    }
    $zone = odella_pricing_active_zone();
    $settings = odella_pricing_settings();
    $hash[]   = 'odella_r9';
    $hash[]   = ( $zone && method_exists( $zone, 'get_id' ) ) ? (string) $zone->get_id() : '';
    $hash[]   = $settings['rounding'] . '|' . $settings['reduce_by'] . '|' . $settings['fee_percent'] . '|' . $settings['round_after_tax'];
    $hash[]   = odella_sale_rules_hash_token();
    return $hash;
}

/* =========================================================================
 * Zone-Aware Automatic Percentage Sale Rules (Georgia / Eurozone / Global)
 * ========================================================================= */

/**
 * Current customer pricing zone key: 'georgia', 'eurozone', or 'global'.
 */
function odella_sale_current_zone_key(): string {
    $zone = function_exists( 'odella_pricing_active_zone' ) ? odella_pricing_active_zone() : null;
    if ( $zone && method_exists( $zone, 'get_id' ) ) {
        $zid = strtolower( (string) $zone->get_id() );
        if ( 'eurozone' === $zid || 'global' === $zid ) {
            return $zid;
        }
    }
    return 'georgia';
}

/**
 * Load all configured sale rules from wp_options.
 *
 * @return array<int, array<string, mixed>>
 */
function odella_sale_rules_all(): array {
    $raw = get_option( 'odella_sale_rules', array() );
    if ( is_string( $raw ) ) {
        $decoded = json_decode( $raw, true );
        $raw     = is_array( $decoded ) ? $decoded : array();
    }
    return is_array( $raw ) ? array_values( $raw ) : array();
}

/**
 * Active sale rules for the current zone and today's date (cached per request).
 *
 * @return array<int, array<string, mixed>>
 */
function odella_sale_rules_active_for_zone(): array {
    static $cache = array();
    $zone_key = odella_sale_current_zone_key();
    if ( isset( $cache[ $zone_key ] ) ) {
        return $cache[ $zone_key ];
    }
    $today  = function_exists( 'current_time' ) ? current_time( 'Y-m-d' ) : gmdate( 'Y-m-d' );
    $active = array();
    foreach ( odella_sale_rules_all() as $rule ) {
        if ( ! is_array( $rule ) || empty( $rule['enabled'] ) ) {
            continue;
        }
        $pct = isset( $rule['percent'] ) ? (float) $rule['percent'] : 0.0;
        if ( $pct <= 0.0 || $pct >= 100.0 ) {
            continue;
        }
        $zones = isset( $rule['zones'] ) && is_array( $rule['zones'] ) ? $rule['zones'] : array();
        if ( ! in_array( $zone_key, $zones, true ) ) {
            continue;
        }
        $start = trim( (string) ( $rule['start_date'] ?? '' ) );
        $end   = trim( (string) ( $rule['end_date'] ?? '' ) );
        if ( '' !== $start && $today < $start ) {
            continue;
        }
        if ( '' !== $end && $today > $end ) {
            continue;
        }
        // Pre-expand category IDs (including child terms & Polylang translations) once per request
        $cat_set = array();
        if ( 'categories' === ( $rule['scope'] ?? '' ) && ! empty( $rule['category_ids'] ) && is_array( $rule['category_ids'] ) ) {
            foreach ( $rule['category_ids'] as $cid ) {
                $cid = (int) $cid;
                if ( $cid <= 0 ) {
                    continue;
                }
                $cat_set[ $cid ] = true;
                $children = get_term_children( $cid, 'product_cat' );
                if ( is_array( $children ) ) {
                    foreach ( $children as $ch ) {
                        $cat_set[ (int) $ch ] = true;
                    }
                }
                if ( function_exists( 'pll_get_term_translations' ) ) {
                    $trs = pll_get_term_translations( $cid );
                    if ( is_array( $trs ) ) {
                        foreach ( $trs as $tr_id ) {
                            $tr_id = (int) $tr_id;
                            if ( $tr_id > 0 ) {
                                $cat_set[ $tr_id ] = true;
                                $tr_ch = get_term_children( $tr_id, 'product_cat' );
                                if ( is_array( $tr_ch ) ) {
                                    foreach ( $tr_ch as $c2 ) {
                                        $cat_set[ (int) $c2 ] = true;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        $prod_set = array();
        if ( 'products' === ( $rule['scope'] ?? '' ) && ! empty( $rule['product_ids'] ) && is_array( $rule['product_ids'] ) ) {
            foreach ( $rule['product_ids'] as $pid ) {
                $pid = (int) $pid;
                if ( $pid <= 0 ) {
                    continue;
                }
                $prod_set[ $pid ] = true;
                if ( function_exists( 'pll_get_post_translations' ) ) {
                    $ptrs = pll_get_post_translations( $pid );
                    if ( is_array( $ptrs ) ) {
                        foreach ( $ptrs as $tpid ) {
                            if ( (int) $tpid > 0 ) {
                                $prod_set[ (int) $tpid ] = true;
                            }
                        }
                    }
                }
            }
        }
        $rule['_cat_set']  = $cat_set;
        $rule['_prod_set'] = $prod_set;
        $active[]          = $rule;
    }
    $cache[ $zone_key ] = $active;
    return $active;
}

function odella_sale_rules_hash_token(): string {
    $rules = odella_sale_rules_active_for_zone();
    if ( empty( $rules ) ) {
        return 'nosale';
    }
    $parts = array( odella_sale_current_zone_key() );
    foreach ( $rules as $r ) {
        $parts[] = (string) ( $r['id'] ?? '' ) . ':' . (string) ( $r['percent'] ?? 0 ) . ':' . (string) ( $r['scope'] ?? '' );
    }
    return md5( implode( '|', $parts ) );
}

function odella_sale_should_apply_context(): bool {
    if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
        // Never alter prices during our own spreadsheet REST pulls/pushes
        $uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
        if ( str_contains( $uri, '/odella-sheet/v1/' ) ) {
            return false;
        }
    }
    if ( is_admin() && ! wp_doing_ajax() ) {
        return false;
    }
    return ! empty( odella_sale_rules_active_for_zone() );
}

/**
 * Highest matching automatic sale percentage (0 if none) for a product/variation.
 */
function odella_sale_best_percent_for_product( WC_Product $product, bool $has_manual_sale = false ): float {
    static $memo = array();
    $parent_id = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : (int) $product->get_id();
    if ( $parent_id <= 0 ) {
        return 0.0;
    }
    $zone_key = odella_sale_current_zone_key();
    $mkey     = $zone_key . ':' . $parent_id . ':' . ( $has_manual_sale ? '1' : '0' );
    if ( isset( $memo[ $mkey ] ) ) {
        return $memo[ $mkey ];
    }
    $rules = odella_sale_rules_active_for_zone();
    if ( empty( $rules ) ) {
        $memo[ $mkey ] = 0.0;
        return 0.0;
    }
    $term_ids = null;
    $best     = 0.0;
    foreach ( $rules as $rule ) {
        if ( $has_manual_sale && ! empty( $rule['exclude_on_sale'] ) ) {
            continue;
        }
        $scope = (string) ( $rule['scope'] ?? 'all' );
        $match = false;
        if ( 'all' === $scope ) {
            $match = true;
        } elseif ( 'products' === $scope ) {
            $match = ! empty( $rule['_prod_set'][ $parent_id ] );
        } elseif ( 'categories' === $scope ) {
            if ( null === $term_ids ) {
                $t = wp_get_post_terms( $parent_id, 'product_cat', array( 'fields' => 'ids' ) );
                $term_ids = is_array( $t ) ? array_map( 'intval', $t ) : array();
            }
            foreach ( $term_ids as $tid ) {
                if ( ! empty( $rule['_cat_set'][ $tid ] ) ) {
                    $match = true;
                    break;
                }
            }
        }
        if ( $match ) {
            $pct = (float) ( $rule['percent'] ?? 0 );
            if ( $pct > $best ) {
                $best = $pct;
            }
        }
    }
    $memo[ $mkey ] = $best;
    return $best;
}

function odella_sale_apply_price_filter( $price, $product ) {
    static $in_filter = false;
    if ( $in_filter || ! $product instanceof WC_Product || ! odella_sale_should_apply_context() ) {
        return $price;
    }
    $in_filter = true;
    try {
        $reg_raw = $product->get_regular_price( 'view' );
        if ( '' === (string) $reg_raw || ! is_numeric( $reg_raw ) || (float) $reg_raw <= 0 ) {
            return $price;
        }
        $reg = (float) $reg_raw;
        $has_manual = ( '' !== (string) $price && is_numeric( $price ) && (float) $price > 0 && (float) $price < $reg );
        $pct = odella_sale_best_percent_for_product( $product, $has_manual );
        if ( $pct <= 0.0 ) {
            return $price;
        }
        $discounted = round( $reg * ( 1.0 - ( $pct / 100.0 ) ), 2 );
        if ( $discounted <= 0 ) {
            return $price;
        }
        if ( $has_manual && (float) $price < $discounted ) {
            return $price;
        }
        return (string) $discounted;
    } finally {
        $in_filter = false;
    }
}

function odella_sale_apply_variation_price_filter( $price, $variation, $product ) {
    if ( ! $variation instanceof WC_Product ) {
        return $price;
    }
    return odella_sale_apply_price_filter( $price, $variation );
}

function odella_sale_apply_is_on_sale( $on_sale, $product ) {
    if ( $on_sale || ! $product instanceof WC_Product || ! odella_sale_should_apply_context() ) {
        return $on_sale;
    }
    $pct = odella_sale_best_percent_for_product( $product, false );
    if ( $pct > 0.0 ) {
        return true;
    }
    return $on_sale;
}

if ( function_exists( 'add_filter' ) ) {
add_filter( 'cron_schedules', 'odella_pricing_cron_schedules' );
add_action( 'init', 'odella_pricing_schedule_rates' );
add_action( 'odella_daily_rates', 'odella_update_zone_rates' );

foreach (
    array(
        'woocommerce_product_get_price',
        'woocommerce_product_get_regular_price',
        'woocommerce_product_get_sale_price',
        'woocommerce_product_variation_get_price',
        'woocommerce_product_variation_get_regular_price',
        'woocommerce_product_variation_get_sale_price',
    ) as $odella_price_hook
) {
    add_filter( $odella_price_hook, 'odella_pricing_round_foreign_price', PHP_INT_MAX - 10, 2 );
}
foreach (
    array(
        'woocommerce_variation_prices_price',
        'woocommerce_variation_prices_regular_price',
        'woocommerce_variation_prices_sale_price',
    ) as $odella_price_hook
) {
    add_filter( $odella_price_hook, 'odella_pricing_round_variation_prices', PHP_INT_MAX - 10, 3 );
}
foreach (
    array(
        'woocommerce_product_get_price',
        'woocommerce_product_get_sale_price',
        'woocommerce_product_variation_get_price',
        'woocommerce_product_variation_get_sale_price',
    ) as $odella_sale_hook
) {
    add_filter( $odella_sale_hook, 'odella_sale_apply_price_filter', PHP_INT_MAX - 5, 2 );
}
foreach (
    array(
        'woocommerce_variation_prices_price',
        'woocommerce_variation_prices_sale_price',
    ) as $odella_sale_hook
) {
    add_filter( $odella_sale_hook, 'odella_sale_apply_variation_price_filter', PHP_INT_MAX - 5, 3 );
}
add_filter( 'woocommerce_product_is_on_sale', 'odella_sale_apply_is_on_sale', PHP_INT_MAX - 5, 2 );
add_filter( 'woocommerce_get_variation_prices_hash', 'odella_pricing_variation_prices_hash', 10, 3 );
add_filter( 'woocommerce_get_price_including_tax', 'odella_pricing_round_including_tax', PHP_INT_MAX, 3 );
}
