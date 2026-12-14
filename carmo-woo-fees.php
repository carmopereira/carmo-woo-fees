<?php
/**
 * Plugin Name:       Carmo Woo Fees
 * Plugin URI:        https://github.com/carmopereira/carmo-woo-fees
 * Description:       Adds configurable percentage and standard fees to WooCommerce cart/checkout based on shipping method, role and country.
 * Version:           1.0.33
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Requires Plugins:  woocommerce
 * Author:            João Carmo Pereira
 * Author URI:        https://profiles.wordpress.org/carmopereira/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       carmo-woo-fees
 * Domain Path:       /languages
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

// Updates from GitHub releases. The WordPress.org build leaves this file out
// (.distignore, npm run plugin-zip:wporg), so that copy updates from the directory.
// Runs before the WooCommerce check so updates keep working without it.
if (file_exists(__DIR__ . '/includes/class-github-updater.php')) {
    require_once __DIR__ . '/includes/class-github-updater.php';
    (new CarmoWooFees\GitHub_Updater(__FILE__, 'carmopereira/carmo-woo-fees'))->register();
}

// Check if WooCommerce plugin is active.
// "active_plugins" is a WordPress core filter, not a custom hook, so it is exempt from the plugin prefix requirement.
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
if (!in_array('woocommerce/woocommerce.php', apply_filters('active_plugins', get_option('active_plugins')))) {
    add_action('admin_notices', function() {
        echo '<div class="notice notice-error"><p>';
        echo '<strong>carmo-woo-fees</strong> requires WooCommerce to be installed and active.';
        echo '</p></div>';
    });
    return;
}

final class Carmo_Woo_Fees {
    /** @var string[] Messages from the current fee calculation */
    private static array $trace = [];

    public static function init(): void {
        // Simple hook to add fees to cart
        add_action('woocommerce_cart_calculate_fees', [self::class, 'add_fees']);

        // Record which fees survive all other plugins (debug)
        add_action('woocommerce_after_calculate_totals', [self::class, 'trace_final_fees'], PHP_INT_MAX);

        // Track when Flexible Shipping method 56 is calculated
        add_filter('flexible_shipping_method_rate_id', [self::class, 'track_method_56_rate_id'], 10, 2);

        // Add browser console debugging
        add_action('wp_footer', [self::class, 'add_console_debug']);

        // AJAX endpoint for debug info
        add_action('wp_ajax_carmo_woo_fees_debug', [self::class, 'ajax_debug_info']);
        add_action('wp_ajax_nopriv_carmo_woo_fees_debug', [self::class, 'ajax_debug_info']);

        // Add settings
        add_filter('woocommerce_settings_tabs_array', [self::class, 'add_settings_tab'], 50);
        add_action('woocommerce_settings_tabs_carmo_fees', [self::class, 'settings_tab']);
        add_action('woocommerce_update_options_carmo_fees', [self::class, 'update_settings']);
    }

    /**
     * Get setting value with default fallback
     */
    private static function get_setting(string $key, mixed $default): mixed {
        return get_option('carmo_woo_fees_' . $key, $default);
    }

    /**
     * Get the target Flexible Shipping method IDs (comma-separated setting)
     *
     * @return int[]
     */
    private static function get_target_method_ids(): array {
        $raw = (string) self::get_setting('shipping_method_id', '56');
        $ids = array_map('intval', preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
    }

    /**
     * Check whether a chosen rate ID belongs to one of the target methods
     *
     * @param int[] $target_ids
     * @return string|null How it matched, or null if it did not
     */
    private static function match_target_method(string $chosen_method, array $target_ids, string $session_key): ?string {
        foreach ($target_ids as $target_id) {
            // Method 1: Check against stored rate ID (from hook)
            $stored_rate_id = get_transient('carmo_woo_fees_method_' . $target_id . '_rate_id_' . $session_key);
            if (!empty($stored_rate_id) && $chosen_method === $stored_rate_id) {
                return "stored rate ID (method $target_id)";
            }

            // Method 2: Rate ID ends with :ID (flexible_shipping_single:56)
            if (preg_match('/:' . $target_id . '$/', $chosen_method)) {
                return "rate ID pattern (ends with :$target_id)";
            }

            // Method 3: flexible_shipping rate ID containing the numeric ID
            if (strpos($chosen_method, 'flexible_shipping') !== false
                && preg_match_all('/\d+/', $chosen_method, $matches)
                && in_array((string) $target_id, $matches[0], true)) {
                return "numeric ID $target_id in rate string";
            }
        }

        return null;
    }

    /**
     * Add settings tab to WooCommerce settings
     */
    public static function add_settings_tab(array $settings_tabs): array {
        $settings_tabs['carmo_fees'] = __('Carmo Fees', 'carmo-woo-fees');
        return $settings_tabs;
    }

    /**
     * Display settings tab content
     */
    public static function settings_tab(): void {
        woocommerce_admin_fields(self::get_settings());
    }

    /**
     * Save settings
     */
    public static function update_settings(): void {
        woocommerce_update_options(self::get_settings());
    }

    /**
     * Get all settings
     */
    public static function get_settings(): array {
        return [
            [
                'title' => __('Carmo Fees Settings', 'carmo-woo-fees'),
                'type'  => 'title',
                'desc'  => __('Configure fees to apply on checkout for specific shipping methods.', 'carmo-woo-fees'),
                'id'    => 'carmo_woo_fees_section'
            ],
            [
                'title'    => __('Flexible Shipping Method IDs', 'carmo-woo-fees'),
                'desc'     => __('Internal IDs of the Flexible Shipping methods, separated by commas (e.g., 57, 65)', 'carmo-woo-fees'),
                'id'       => 'carmo_woo_fees_shipping_method_id',
                'type'     => 'text',
                'default'  => '56',
            ],
            [
                'title' => __('Percentage Fee', 'carmo-woo-fees'),
                'type'  => 'title',
                'desc'  => '',
                'id'    => 'carmo_woo_fees_percentage_section'
            ],
            [
                'title'    => __('Percentage Fee Name', 'carmo-woo-fees'),
                'desc'     => __('Name displayed for the percentage fee', 'carmo-woo-fees'),
                'id'       => 'carmo_woo_fees_percentage_name',
                'type'     => 'text',
                'default'  => __('Fee', 'carmo-woo-fees'),
            ],
            [
                'title'    => __('Percentage Fee Rate (%)', 'carmo-woo-fees'),
                'desc'     => __('Percentage to apply (e.g., 15 for 15%)', 'carmo-woo-fees'),
                'id'       => 'carmo_woo_fees_percentage_rate',
                'type'     => 'number',
                'default'  => '15',
                'custom_attributes' => [
                    'min'  => '0',
                    'step' => '0.01',
                ],
            ],
            [
                'title' => __('Standard Fee', 'carmo-woo-fees'),
                'type'  => 'title',
                'desc'  => '',
                'id'    => 'carmo_woo_fees_standard_section'
            ],
            [
                'title'    => __('Standard Fee Name', 'carmo-woo-fees'),
                'desc'     => __('Name displayed for the standard fee', 'carmo-woo-fees'),
                'id'       => 'carmo_woo_fees_standard_name',
                'type'     => 'text',
                'default'  => __('Standard Fee', 'carmo-woo-fees'),
            ],
            [
                'title'    => __('Standard Fee Amount', 'carmo-woo-fees'),
                'desc'     => __('Fixed fee amount to apply', 'carmo-woo-fees'),
                'id'       => 'carmo_woo_fees_standard_amount',
                'type'     => 'number',
                'default'  => '54.69',
                'custom_attributes' => [
                    'min'  => '0',
                    'step' => '0.01',
                ],
            ],
            [
                'type' => 'sectionend',
                'id'   => 'carmo_woo_fees_section'
            ]
        ];
    }

    /**
     * AJAX handler to get debug info
     */
    public static function ajax_debug_info(): void {
        $session_key = WC()->session ? WC()->session->get_customer_id() : 'guest';
        $target_method_ids = self::get_target_method_ids();
        $chosen_methods = WC()->session ? WC()->session->get('chosen_shipping_methods') : [];

        $match_status = 'N/A';
        $match_method = '';

        if (!empty($chosen_methods) && is_array($chosen_methods)) {
            $match = self::match_target_method((string) $chosen_methods[0], $target_method_ids, (string) $session_key);
            if ($match !== null) {
                $match_status = '✅ MATCH';
                $match_method = $match;
            } else {
                $match_status = '❌ No match';
            }
        }

        wp_send_json_success([
            'session_key' => $session_key,
            'chosen_methods' => $chosen_methods,
            'target_method_id' => implode(', ', $target_method_ids),
            'match_status' => $match_status,
            'match_method' => $match_method,
            'last_calculation' => WC()->session ? (array) WC()->session->get('carmo_woo_fees_debug') : [],
        ]);
    }

    /**
     * Add browser console debugging (dynamic)
     * Only enabled when URL contains ?debug=1
     */
    public static function add_console_debug(): void {
        // Only enable debug mode when explicitly requested via URL parameter.
        // Read-only, non-destructive toggle (no state change), so nonce verification does not apply.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!isset($_GET['debug']) || sanitize_text_field(wp_unslash($_GET['debug'])) !== '1') {
            return;
        }

        if (!is_checkout() && !is_cart()) {
            return;
        }
        ?>
        <script>
        (function() {
            const ajaxUrl = '<?php echo esc_url(admin_url('admin-ajax.php')); ?>';

            function getBlockCart() {
                if (!window.wp || !wp.data || !wp.data.select('wc/store/cart')) {
                    return null;
                }
                return wp.data.select('wc/store/cart').getCartData();
            }

            function logCarmoDebug(reason) {
                const body = new URLSearchParams({ action: 'carmo_woo_fees_debug' });

                fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
                    .then(function(r) { return r.json(); })
                    .then(function(response) {
                        if (!response || !response.success) {
                            console.warn('Carmo Woo Fees debug: unexpected response', response);
                            return;
                        }
                        const d = response.data;
                        console.groupCollapsed('=== Carmo Woo Fees Debug === ' + new Date().toLocaleTimeString() + (reason ? ' (' + reason + ')' : ''));
                        console.log('Session Key:', d.session_key);
                        console.log('Chosen Shipping Methods (Server):', d.chosen_methods);
                        console.log('Target Method IDs:', d.target_method_id);
                        console.log('Match Status:', d.match_status, d.match_method || '');
                        const blockCart = getBlockCart();
                        if (blockCart) {
                            console.log('Fees shown in checkout:', (blockCart.fees || []).length
                                ? blockCart.fees.map(function(f) { return f.key + ' | ' + f.name + ' | ' + f.totals.total; })
                                : 'none');
                        }
                        console.log('Last fee calculation:');
                        d.last_calculation.forEach(function(line) { console.log('  ' + line); });
                        console.groupEnd();
                    })
                    .catch(function(err) { console.warn('Carmo Woo Fees debug failed:', err); });
            }

            // Log on page load
            logCarmoDebug('page load');

            // Classic cart/checkout: refresh after WooCommerce updates
            if (window.jQuery) {
                jQuery(document.body).on('updated_checkout updated_cart_totals', function(e) {
                    setTimeout(function() { logCarmoDebug(e.type); }, 500);
                });
            }

            // Block cart/checkout: refresh when shipping rates or fees change.
            // The cart store is registered by scripts that may load after this one.
            window.addEventListener('load', function() {
                if (!getBlockCart()) {
                    return;
                }
                let lastKey = '';
                let timer = null;
                wp.data.subscribe(function() {
                    const cart = getBlockCart();
                    const selected = (cart.shippingRates || []).map(function(p) {
                        return (p.shipping_rates || []).filter(function(r) { return r.selected; }).map(function(r) { return r.rate_id; }).join(',');
                    }).join('|');
                    const key = selected + '#' + (cart.fees || []).map(function(f) { return f.key + ':' + f.totals.total; }).join(',')
                        + '#' + (cart.shippingAddress ? cart.shippingAddress.country : '');
                    if (key !== lastKey) {
                        lastKey = key;
                        clearTimeout(timer);
                        timer = setTimeout(function() { logCarmoDebug('cart changed: ' + selected); }, 500);
                    }
                });
            });
        })();
        </script>
        <?php
    }

    /**
     * Track the rate ID for Flexible Shipping method
     *
     * @param string $rate_id The formatted rate ID (e.g., flexible_shipping_1_express)
     * @param array $shipping_method The method settings including internal ID
     * @return string The unmodified rate ID (pass-through filter)
     */
    public static function track_method_56_rate_id(string $rate_id, array $shipping_method): string {
        $logger = wc_get_logger();
        $log_context = ['source' => 'carmo-woo-fees'];

        $target_method_ids = self::get_target_method_ids();

        // DEBUG: Log all method data
        $method_id = $shipping_method['id'] ?? null;
        $logger->info("=== Flexible Shipping Method Rate ID Hook ===", $log_context);
        $logger->info("Rate ID: $rate_id", $log_context);
        $logger->info("Method ID: " . wp_json_encode($method_id), $log_context);
        $logger->info("Full shipping_method array: " . wp_json_encode($shipping_method), $log_context);

        // Check if this is the target method
        if (in_array((int) $method_id, $target_method_ids, true)) {
            $target_method_id = (int) $method_id;

            // Store the rate ID in a transient for this session
            $session_key = WC()->session ? WC()->session->get_customer_id() : 'guest';
            set_transient('carmo_woo_fees_method_' . $target_method_id . '_rate_id_' . $session_key, $rate_id, HOUR_IN_SECONDS);

            $logger->info("✓✓✓ MATCHED! Tracked method $target_method_id with rate ID: $rate_id (session: $session_key)", $log_context);
        } else {
            $logger->info("Method ID '$method_id' does not match targets " . implode(', ', $target_method_ids), $log_context);
        }

        return $rate_id;
    }

    /**
     * Add fees to cart - only for customers and guests
     */
    public static function add_fees(\WC_Cart $cart): void {
        self::$trace = [];

        try {
            self::apply_fees($cart);
        } finally {
            // Keep the last decision so the ?debug=1 console can show it
            if (WC()->session) {
                WC()->session->set('carmo_woo_fees_debug', self::$trace);
            }
        }
    }

    /**
     * Record the fees left in the cart after every plugin has run
     *
     * If a fee was added by add_fees() but is missing here, another plugin removed it.
     */
    public static function trace_final_fees(\WC_Cart $cart): void {
        $fees = [];
        foreach ($cart->get_fees() as $fee) {
            $fees[] = $fee->id . ' (' . $fee->name . ': ' . $fee->total . ')';
        }

        self::trace('Fees in cart after all calculations: ' . ($fees ? implode('; ', $fees) : 'none'));

        if (WC()->session) {
            WC()->session->set('carmo_woo_fees_debug', self::$trace);
        }
    }

    /**
     * Log a message and keep it in the trace of the current fee calculation
     */
    private static function trace(string $message, string $level = 'info'): void {
        wc_get_logger()->log($level, $message, ['source' => 'carmo-woo-fees']);
        self::$trace[] = ($level === 'info' ? '' : strtoupper($level) . ': ') . $message;
    }

    /**
     * Check the conditions and add the fees
     */
    private static function apply_fees(\WC_Cart $cart): void {
        self::trace('=== add_fees CALLED ===');

        // Only apply fees to guests and customers
        if (is_user_logged_in()) {
            $user = wp_get_current_user();
            if (empty($user->roles) || !in_array('customer', $user->roles, true)) {
                self::trace('Fees not applied - user is not a customer (roles: ' . implode(', ', $user->roles) . ')');
                return;
            }
        }

        self::trace('✓ User is guest or customer');

        // Only apply fees if shipping country is US
        $customer = WC()->customer;
        if (!$customer instanceof \WC_Customer) {
            self::trace('Fees not applied - customer object not available');
            return;
        }

        $shipping_country = $customer->get_shipping_country();
        if (empty($shipping_country)) {
            $shipping_country = $customer->get_billing_country();
        }

        if (strtoupper($shipping_country) !== 'US') {
            self::trace("Fees not applied - shipping country is '$shipping_country', not US");
            return;
        }

        self::trace('✓ Shipping country is US');

        // Get settings
        $target_method_ids = self::get_target_method_ids();
        $target_list = implode(', ', $target_method_ids);
        $percentage_name = self::get_setting('percentage_name', __('Fee', 'carmo-woo-fees'));
        $percentage_rate = (float) self::get_setting('percentage_rate', 15) / 100;
        $standard_name = self::get_setting('standard_name', __('Standard Fee', 'carmo-woo-fees'));
        $standard_amount = (float) self::get_setting('standard_amount', 54.69);
        self::trace("Settings: methods=[$target_list], percentage='$percentage_name' " . ($percentage_rate * 100) . "%, standard='$standard_name' $standard_amount");

        // Only apply fees if target Flexible Shipping method is selected
        $chosen_methods = WC()->session->get('chosen_shipping_methods');
        self::trace("DEBUG: Chosen shipping methods: " . wp_json_encode($chosen_methods));

        if (empty($chosen_methods) || !is_array($chosen_methods)) {
            self::trace('Fees not applied - no shipping method chosen');
            return;
        }

        $chosen_method = $chosen_methods[0]; // First shipping method
        self::trace("DEBUG: Selected method: '$chosen_method'");

        // Session key used for the stored rate IDs
        $session_key = WC()->session->get_customer_id();
        self::trace("DEBUG: Session key: '$session_key'");

        // Check if one of the target methods is selected
        $match = self::match_target_method((string) $chosen_method, $target_method_ids, (string) $session_key);

        if ($match === null) {
            self::trace("Fees not applied - chosen method '$chosen_method' is not one of methods $target_list");
            return;
        }

        self::trace("✓ Matched via $match - applying fees");

        $subtotal = (float) $cart->get_subtotal();
        $shipping_total = (float) $cart->get_shipping_total();
        $base_amount = $subtotal + $shipping_total;

        self::trace("Calculating fees: subtotal=$subtotal, shipping=$shipping_total, base=$base_amount");

        // Add percentage fee
        if ($base_amount > 0 && $percentage_rate > 0) {
            $percentage_fee = $base_amount * $percentage_rate;
            self::add_fee_with_id($cart, 'carmo-woo-fees-percentage', (string) $percentage_name, $percentage_fee);
        } else {
            self::trace("Percentage fee skipped: base=$base_amount, rate=$percentage_rate", 'warning');
        }

        // Add standard fee
        if ($standard_amount > 0) {
            self::add_fee_with_id($cart, 'carmo-woo-fees-standard', (string) $standard_name, $standard_amount);
        } else {
            self::trace("Standard fee skipped: amount=$standard_amount", 'warning');
        }
    }

    /**
     * Add a fee with a fixed ID.
     *
     * WC_Cart::add_fee() derives the fee ID from its name, so two fees with the same
     * (or empty) name, or a fee from another plugin with the same name, silently
     * collide and only one is kept. A fixed ID avoids that.
     */
    private static function add_fee_with_id(\WC_Cart $cart, string $id, string $name, float $amount): void {
        $result = $cart->fees_api()->add_fee([
            'id'      => $id,
            'name'    => $name,
            'amount'  => $amount,
            'taxable' => false,
        ]);

        if (is_wp_error($result)) {
            self::trace("Fee '$name' ($id) not added: " . $result->get_error_message(), 'error');
            return;
        }

        self::trace("✓ Fee added: $amount ($name, id: $id)");
    }
}

add_action('woocommerce_init', [Carmo_Woo_Fees::class, 'init']);
