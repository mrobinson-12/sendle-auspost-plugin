<?php
/**
 * Plugin Name: Sendle + AusPost Shipping for WooCommerce
 * Description: Adds Sendle Standard, AusPost Priority, and AusPost Express shipping methods with live rate calculation.
 * Version: 1.0.0
 * Author: OpenAI
 * Requires Plugins: woocommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('WC_Sendle_AusPost_Shipping')) {
    final class WC_Sendle_AusPost_Shipping {
        public function __construct() {
            add_action('plugins_loaded', [$this, 'init']);
        }

        public function init() {
            if (!class_exists('WC_Shipping_Method')) {
                return;
            }

            add_filter('woocommerce_shipping_methods', [$this, 'register_methods']);
        }

        public function register_methods($methods) {
            $methods['sendle_standard'] = 'WC_Shipping_Sendle_Standard';
            $methods['auspost_priority'] = 'WC_Shipping_AusPost_Priority';
            $methods['auspost_express'] = 'WC_Shipping_AusPost_Express';

            return $methods;
        }
    }
}

new WC_Sendle_AusPost_Shipping();

if (!class_exists('WC_Shipping_Sendle_Base')) {
    abstract class WC_Shipping_Sendle_Base extends WC_Shipping_Method {
        protected $debug;

        public function init() {
            $this->init_form_fields();
            $this->init_settings();

            $this->enabled = $this->get_option('enabled');
            $this->title = $this->get_option('title');
            $this->debug = $this->get_option('debug') === 'yes';

            add_action('woocommerce_update_options_shipping_' . $this->id, [$this, 'process_admin_options']);
        }

        protected function get_package_metrics($package) {
            $total_weight = 0;
            $max_length = 0;
            $max_width = 0;
            $max_height = 0;
            $total_volume = 0;
            $has_items = false;

            foreach ($package['contents'] as $item) {
                if (!isset($item['data']) || !$item['data']->needs_shipping()) {
                    continue;
                }

                $product = $item['data'];
                $quantity = max(1, $item['quantity']);
                $weight = (float) wc_get_weight($product->get_weight(), 'kg');
                $length = (float) wc_get_dimension($product->get_length(), 'cm');
                $width = (float) wc_get_dimension($product->get_width(), 'cm');
                $height = (float) wc_get_dimension($product->get_height(), 'cm');

                $has_items = true;
                $total_weight += $weight * $quantity;
                $max_length = max($max_length, $length);
                $max_width = max($max_width, $width);
                $max_height = max($max_height, $height);
                if ($length > 0 && $width > 0 && $height > 0) {
                    $total_volume += ($length * $width * $height) * $quantity;
                }
            }

            return [
                'has_items' => $has_items,
                'weight' => $has_items ? max(0.1, $total_weight) : 0,
                'length' => $has_items ? max(1, $max_length) : 0,
                'width' => $has_items ? max(1, $max_width) : 0,
                'height' => $has_items ? max(1, $max_height) : 0,
                'volume' => $has_items ? max(1, $total_volume) : 0,
            ];
        }

        protected function log_debug($message) {
            if (!$this->debug) {
                return;
            }

            if (class_exists('WC_Logger')) {
                $logger = wc_get_logger();
                $logger->debug($message, ['source' => $this->id]);
            }
        }

        protected function build_cache_key(array $metrics, array $destination, $service_code = '') {
            $key_data = [
                'method' => $this->id,
                'service' => (string) $service_code,
                'weight' => (float) $metrics['weight'],
                'length' => (float) $metrics['length'],
                'width' => (float) $metrics['width'],
                'height' => (float) $metrics['height'],
                'volume' => (float) $metrics['volume'],
                'postcode' => $destination['postcode'] ?? '',
                'country' => $destination['country'] ?? '',
            ];

            return 'wc_sendle_auspost_' . md5(wp_json_encode($key_data));
        }
    }
}

if (!class_exists('WC_Shipping_Sendle_Standard')) {
    class WC_Shipping_Sendle_Standard extends WC_Shipping_Sendle_Base {
        public function __construct() {
            $this->id = 'sendle_standard';
            $this->method_title = __('Sendle Standard', 'sendle-auspost');
            $this->method_description = __('Live Sendle standard shipping rates.', 'sendle-auspost');
            $this->supports = ['shipping-zones', 'instance-settings'];

            $this->init();
        }

        public function init_form_fields() {
            $this->form_fields = [
                'enabled' => [
                    'title' => __('Enable', 'sendle-auspost'),
                    'type' => 'checkbox',
                    'label' => __('Enable Sendle Standard', 'sendle-auspost'),
                    'default' => 'yes',
                ],
                'title' => [
                    'title' => __('Method title', 'sendle-auspost'),
                    'type' => 'text',
                    'default' => __('Standard (Sendle)', 'sendle-auspost'),
                ],
                'sendle_id' => [
                    'title' => __('Sendle ID', 'sendle-auspost'),
                    'type' => 'text',
                    'default' => '',
                ],
                'sendle_api_key' => [
                    'title' => __('Sendle API Key', 'sendle-auspost'),
                    'type' => 'password',
                    'default' => '',
                ],
                'sandbox' => [
                    'title' => __('Sandbox Mode', 'sendle-auspost'),
                    'type' => 'checkbox',
                    'label' => __('Use Sendle Sandbox', 'sendle-auspost'),
                    'default' => 'no',
                ],
                'pickup_suburb' => [
                    'title' => __('Pickup suburb', 'sendle-auspost'),
                    'type' => 'text',
                    'default' => '',
                ],
                'pickup_postcode' => [
                    'title' => __('Pickup postcode', 'sendle-auspost'),
                    'type' => 'text',
                    'default' => '',
                ],
                'pickup_country' => [
                    'title' => __('Pickup country (ISO2)', 'sendle-auspost'),
                    'type' => 'text',
                    'default' => 'AU',
                ],
                'fallback_cost' => [
                    'title' => __('Fallback cost', 'sendle-auspost'),
                    'type' => 'price',
                    'default' => '',
                    'description' => __('Used if the Sendle rate API is unavailable.', 'sendle-auspost'),
                ],
                'debug' => [
                    'title' => __('Debug log', 'sendle-auspost'),
                    'type' => 'checkbox',
                    'label' => __('Enable logging', 'sendle-auspost'),
                    'default' => 'no',
                ],
            ];
        }

        public function calculate_shipping($package = []) {
            $metrics = $this->get_package_metrics($package);
            if (!$metrics['has_items']) {
                return;
            }

            $sendle_id = $this->get_option('sendle_id');
            $sendle_key = $this->get_option('sendle_api_key');
            $pickup_suburb = $this->get_option('pickup_suburb');
            $pickup_postcode = $this->get_option('pickup_postcode');
            $pickup_country = $this->get_option('pickup_country');

            $destination = $package['destination'];

            $rate_cost = $this->get_fallback_cost();

            if ($sendle_id && $sendle_key && $pickup_suburb && $pickup_postcode && $pickup_country && !empty($destination['postcode']) && !empty($destination['country'])) {
                $cache_key = $this->build_cache_key($metrics, $destination, 'sendle');
                $cached_rate = get_transient($cache_key);
                if ($cached_rate !== false) {
                    $rate_cost = (float) $cached_rate;
                } else {
                    $endpoint = $this->get_option('sandbox') === 'yes'
                        ? 'https://sandbox.sendle.com/api/quote'
                        : 'https://api.sendle.com/api/quote';

                    $delivery_suburb = $destination['city'] ?: $destination['state'];
                    $delivery_suburb = $delivery_suburb ?: $destination['postcode'];
                    $volume = round($metrics['volume'], 2);

                    $query = [
                        'pickup_suburb' => $pickup_suburb,
                        'pickup_postcode' => $pickup_postcode,
                        'pickup_country' => $pickup_country,
                        'delivery_suburb' => $delivery_suburb,
                        'delivery_postcode' => $destination['postcode'],
                        'delivery_country' => $destination['country'],
                        'weight_value' => $metrics['weight'],
                        'weight_units' => 'kg',
                        'volume_value' => $volume,
                        'volume_units' => 'cubic_cm',
                    ];

                    $url = add_query_arg($query, $endpoint);

                    $response = wp_remote_get($url, [
                        'headers' => [
                            'Authorization' => 'Basic ' . base64_encode($sendle_id . ':' . $sendle_key),
                        ],
                        'timeout' => 15,
                    ]);

                    if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
                        $data = json_decode(wp_remote_retrieve_body($response), true);
                        if (isset($data['quote']['gross']['amount'])) {
                            $rate_cost = (float) $data['quote']['gross']['amount'];
                            set_transient($cache_key, $rate_cost, HOUR_IN_SECONDS);
                        } else {
                            $this->log_debug('Sendle API response missing quote amount.');
                        }
                    } else {
                        $this->log_debug('Sendle API error: ' . (is_wp_error($response) ? $response->get_error_message() : 'Unexpected response.'));
                    }
                }
            }

            if ($rate_cost !== null) {
                $rate = [
                    'id' => $this->id,
                    'label' => $this->title,
                    'cost' => $rate_cost,
                    'package' => $package,
                ];

                $this->add_rate($rate);
            }
        }

        private function get_fallback_cost() {
            $fallback = $this->get_option('fallback_cost');
            return $fallback === '' ? null : (float) $fallback;
        }
    }
}

if (!class_exists('WC_Shipping_AusPost_Base')) {
    abstract class WC_Shipping_AusPost_Base extends WC_Shipping_Sendle_Base {
        protected function get_auspost_rate($package, $service_code) {
            $metrics = $this->get_package_metrics($package);
            $api_key = $this->get_option('auspost_api_key');
            $from_postcode = $this->get_option('from_postcode');
            $fallback = $this->get_option('fallback_cost');

            if (!$metrics['has_items']) {
                return null;
            }

            if (!$api_key || !$from_postcode || empty($package['destination']['postcode'])) {
                return $fallback === '' ? null : (float) $fallback;
            }

            $destination = $package['destination'];
            if (!empty($destination['country']) && strtoupper($destination['country']) !== 'AU') {
                return null;
            }

            $cache_key = $this->build_cache_key($metrics, $destination, $service_code);
            $cached_rate = get_transient($cache_key);
            if ($cached_rate !== false) {
                return (float) $cached_rate;
            }

            $url = add_query_arg([
                'from_postcode' => $from_postcode,
                'to_postcode' => $destination['postcode'],
                'length' => $metrics['length'],
                'width' => $metrics['width'],
                'height' => $metrics['height'],
                'weight' => $metrics['weight'],
                'service_code' => $service_code,
            ], 'https://digitalapi.auspost.com.au/postage/parcel/domestic/calculate.json');

            $response = wp_remote_get($url, [
                'headers' => [
                    'AUTH-KEY' => $api_key,
                ],
                'timeout' => 15,
            ]);

            if (is_wp_error($response)) {
                $this->log_debug('AusPost API error: ' . $response->get_error_message());
                return $fallback === '' ? null : (float) $fallback;
            }

            if (wp_remote_retrieve_response_code($response) !== 200) {
                $this->log_debug('AusPost API non-200 response.');
                return $fallback === '' ? null : (float) $fallback;
            }

            $data = json_decode(wp_remote_retrieve_body($response), true);
            if (isset($data['postage_result']['total_cost'])) {
                $rate = (float) $data['postage_result']['total_cost'];
                set_transient($cache_key, $rate, HOUR_IN_SECONDS);
                return $rate;
            }

            $this->log_debug('AusPost API response missing total_cost.');

            return $fallback === '' ? null : (float) $fallback;
        }
    }
}

if (!class_exists('WC_Shipping_AusPost_Priority')) {
    class WC_Shipping_AusPost_Priority extends WC_Shipping_AusPost_Base {
        public function __construct() {
            $this->id = 'auspost_priority';
            $this->method_title = __('AusPost Priority', 'sendle-auspost');
            $this->method_description = __('Live AusPost priority rates.', 'sendle-auspost');
            $this->supports = ['shipping-zones', 'instance-settings'];

            $this->init();
        }

        public function init_form_fields() {
            $this->form_fields = [
                'enabled' => [
                    'title' => __('Enable', 'sendle-auspost'),
                    'type' => 'checkbox',
                    'label' => __('Enable AusPost Priority', 'sendle-auspost'),
                    'default' => 'yes',
                ],
                'title' => [
                    'title' => __('Method title', 'sendle-auspost'),
                    'type' => 'text',
                    'default' => __('Priority (AusPost)', 'sendle-auspost'),
                ],
                'auspost_api_key' => [
                    'title' => __('AusPost API Key', 'sendle-auspost'),
                    'type' => 'password',
                    'default' => '',
                ],
                'from_postcode' => [
                    'title' => __('From postcode', 'sendle-auspost'),
                    'type' => 'text',
                    'default' => '',
                ],
                'fallback_cost' => [
                    'title' => __('Fallback cost', 'sendle-auspost'),
                    'type' => 'price',
                    'default' => '',
                    'description' => __('Used if the AusPost rate API is unavailable.', 'sendle-auspost'),
                ],
                'debug' => [
                    'title' => __('Debug log', 'sendle-auspost'),
                    'type' => 'checkbox',
                    'label' => __('Enable logging', 'sendle-auspost'),
                    'default' => 'no',
                ],
            ];
        }

        public function calculate_shipping($package = []) {
            $rate_cost = $this->get_auspost_rate($package, 'AUS_PARCEL_REGULAR');

            if ($rate_cost !== null) {
                $this->add_rate([
                    'id' => $this->id,
                    'label' => $this->title,
                    'cost' => $rate_cost,
                    'package' => $package,
                ]);
            }
        }
    }
}

if (!class_exists('WC_Shipping_AusPost_Express')) {
    class WC_Shipping_AusPost_Express extends WC_Shipping_AusPost_Base {
        public function __construct() {
            $this->id = 'auspost_express';
            $this->method_title = __('AusPost Express', 'sendle-auspost');
            $this->method_description = __('Live AusPost express rates.', 'sendle-auspost');
            $this->supports = ['shipping-zones', 'instance-settings'];

            $this->init();
        }

        public function init_form_fields() {
            $this->form_fields = [
                'enabled' => [
                    'title' => __('Enable', 'sendle-auspost'),
                    'type' => 'checkbox',
                    'label' => __('Enable AusPost Express', 'sendle-auspost'),
                    'default' => 'yes',
                ],
                'title' => [
                    'title' => __('Method title', 'sendle-auspost'),
                    'type' => 'text',
                    'default' => __('Express (AusPost)', 'sendle-auspost'),
                ],
                'auspost_api_key' => [
                    'title' => __('AusPost API Key', 'sendle-auspost'),
                    'type' => 'password',
                    'default' => '',
                ],
                'from_postcode' => [
                    'title' => __('From postcode', 'sendle-auspost'),
                    'type' => 'text',
                    'default' => '',
                ],
                'fallback_cost' => [
                    'title' => __('Fallback cost', 'sendle-auspost'),
                    'type' => 'price',
                    'default' => '',
                    'description' => __('Used if the AusPost rate API is unavailable.', 'sendle-auspost'),
                ],
                'debug' => [
                    'title' => __('Debug log', 'sendle-auspost'),
                    'type' => 'checkbox',
                    'label' => __('Enable logging', 'sendle-auspost'),
                    'default' => 'no',
                ],
            ];
        }

        public function calculate_shipping($package = []) {
            $rate_cost = $this->get_auspost_rate($package, 'AUS_PARCEL_EXPRESS');

            if ($rate_cost !== null) {
                $this->add_rate([
                    'id' => $this->id,
                    'label' => $this->title,
                    'cost' => $rate_cost,
                    'package' => $package,
                ]);
            }
        }
    }
}
