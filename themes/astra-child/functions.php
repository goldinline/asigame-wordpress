<?php
/**
 * Astra Child functions
 */

add_action( 'wp_enqueue_scripts', function () {
	// Astra parent already enqueues its own CSS.
	// We just enqueue child CSS and make it load after parent.
	wp_enqueue_style(
		'astra-child',
		get_stylesheet_directory_uri() . '/style.css',
		array( 'astra-theme-css' ), // Parent handle used by Astra.
		wp_get_theme()->get( 'Version' )
	);
}, 20 );

add_action('template_redirect', function() {
    if ( is_front_page() ) {
        wp_redirect( home_url( '/buyback_item/' ) );
        exit;
    }
});


// Remove archive title for buyback_item
// add_filter( 'get_the_archive_title', function( $title ) {
 //    if ( is_post_type_archive( 'buyback_item' ) ) {
  //       return ''; // no title
   //  }
  //   return $title;
// });

// Remove meta (author & date) from buyback_item archive
add_action( 'wp', function() {
    if ( is_post_type_archive( 'buyback_item' ) ) {
        remove_action( 'astra_entry_after', 'astra_entry_footer_markup' ); // if Astra adds meta in footer
        remove_action( 'astra_entry_content_blog', 'astra_blog_post_meta' ); // typical Astra meta
    }
});

/**
 * 3. Optimize thumbnail size for buyback_item archive
 */
add_action( 'after_setup_theme', function() {
    add_image_size( 'buyback-thumb', 300, 300, true ); // 300x300 cropped
});

add_filter( 'post_thumbnail_size', function( $size ) {
    if ( is_post_type_archive( 'buyback_item' ) ) {
        return 'buyback-thumb';
    }
    return $size;
});

function custom_ivory_search_placeholder( $form ) {
    $form = str_replace( 'placeholder="Search here..."', 'placeholder="Type your keyword..."', $form );
    return $form;
}
add_filter( 'get_search_form', 'custom_ivory_search_placeholder' );



// === Buyback Meta Inspector (Edit Screen) ===
add_action('add_meta_boxes', function() {
    $screen = 'buyback_item'; // CPT slug
    add_meta_box('bbt_meta_inspector', 'Buyback Meta Inspector', function($post){
        $meta = get_post_meta($post->ID);
        echo '<p>Post ID: <code>'.intval($post->ID).'</code></p>';
        if (empty($meta)) { echo '<p><em>No meta found.</em></p>'; return; }
        echo '<table class="widefat striped" style="max-height:400px; overflow:auto; display:block;"><thead><tr><th>Meta Key</th><th>Sample Value</th></tr></thead><tbody>';
        foreach ($meta as $k => $vals) {
            $v = is_array($vals) ? reset($vals) : $vals;
            echo '<tr><td><code>'.esc_html($k).'</code></td><td><code>'.esc_html(is_scalar($v) ? (string)$v : wp_json_encode($v)) .'</code></td></tr>';
        }
        echo '</tbody></table>';
        echo '<p style="margin-top:8px">Copy the price meta keys (e.g. <code>_price_new</code>) and paste them into Settings → Buyback Feed → Price Source Mapping.</p>';
    }, $screen, 'side', 'high');
});


// === Tools → Buyback Meta Inspector (any Post ID) ===
add_action('admin_menu', function(){
    add_management_page('Buyback Meta Inspector', 'Buyback Meta Inspector', 'manage_options', 'bbt-meta-inspector', function(){
        if (!current_user_can('manage_options')) return;
        $pid = isset($_GET['post_id']) ? intval($_GET['post_id']) : 0;
        echo '<div class="wrap"><h1>Buyback Meta Inspector</h1>';
        echo '<form method="get" action=""><input type="hidden" name="page" value="bbt-meta-inspector">';
        echo '<p><label>Post ID: <input type="number" name="post_id" value="'.($pid ?: '').'"></label> ';
        submit_button('Inspect', 'secondary', '', false);
        echo '</p></form>';

        if ($pid) {
            $post = get_post($pid);
            if ($post) {
                echo '<h2>Post: '.esc_html($post->post_title).' (ID '.$pid.')</h2>';
                $meta = get_post_meta($pid);
                if (empty($meta)) {
                    echo '<p><em>No meta found.</em></p>';
                } else {
                    echo '<table class="widefat striped"><thead><tr><th>Meta Key</th><th>Sample Value</th></tr></thead><tbody>';
                    foreach ($meta as $k => $vals) {
                        $v = is_array($vals) ? reset($vals) : $vals;
                        echo '<tr><td><code>'.esc_html($k).'</code></td><td><code>'.esc_html(is_scalar($v) ? (string)$v : wp_json_encode($v)) .'</code></td></tr>';
                    }
                    echo '</tbody></table>';
                }
            } else {
                echo '<p><strong>Invalid Post ID.</strong></p>';
            }
        }
        echo '</div>';
    });
});


// === Buyback Checkout Fixes ===
// Force the checkout URL to the custom buyback checkout page
add_filter( 'woocommerce_get_checkout_url', function( $url ) {
    return home_url( '/buyback-checkout/' );
} );

// Prevent WooCommerce from redirecting when the WC cart is empty on the buyback checkout page
add_filter( 'woocommerce_checkout_redirect_empty_cart', function( $should_redirect ) {
    if ( is_page( 'buyback-checkout' ) ) {
        return false;
    }
    return $should_redirect;
} );
