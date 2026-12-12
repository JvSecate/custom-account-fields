<?php
/**
 * CPF / CNPJ fields on the classic WooCommerce checkout.
 *
 * Saves the values as order meta `_billing_persontype`, `_billing_cpf` and
 * `_billing_cnpj` (the same keys used by Brazilian Market on WooCommerce), which
 * the order REST API / webhook then exposes to ERPs such as Bling.
 */

defined('ABSPATH') || exit;

final class Custom_Account_Fields_Checkout_Documents {
    public static function init(): void {
        if (!apply_filters('custom_account_fields_checkout_documents_enabled', true)) {
            return;
        }
        add_filter('woocommerce_checkout_fields', [self::class, 'add_fields']);
        add_filter('woocommerce_checkout_posted_data', [self::class, 'map_type_for_pagbank'], 5);
        add_action('woocommerce_after_checkout_validation', [self::class, 'validate'], 10, 2);
        add_action('woocommerce_checkout_update_order_meta', [self::class, 'save_order_meta'], 10, 1);
        add_action('woocommerce_checkout_update_user_meta', [self::class, 'save_user_meta'], 10, 2);
        add_action('wp_footer', [self::class, 'toggle_script']);
    }

    public static function add_fields(array $fields): array {
        $fields['billing']['billing_persontype'] = [
            'type'     => 'select',
            'label'    => __('Person type', 'custom-account-fields'),
            'required' => true,
            'class'    => ['form-row-wide'],
            'priority' => 25,
            'options'  => [
                'F' => __('Individual (CPF)', 'custom-account-fields'),
                'J' => __('Company (CNPJ)', 'custom-account-fields'),
            ],
        ];
        $fields['billing']['billing_cpf'] = [
            'type'              => 'text',
            'label'             => __('CPF', 'custom-account-fields'),
            'required'          => false,
            'class'             => ['form-row-wide', 'caf-doc-cpf'],
            'priority'          => 26,
            'custom_attributes' => ['inputmode' => 'numeric', 'autocomplete' => 'off'],
        ];
        $fields['billing']['billing_cnpj'] = [
            'type'              => 'text',
            'label'             => __('CNPJ', 'custom-account-fields'),
            'required'          => false,
            'class'             => ['form-row-wide', 'caf-doc-cnpj'],
            'priority'          => 27,
            'custom_attributes' => ['inputmode' => 'numeric', 'autocomplete' => 'off'],
        ];
        return $fields;
    }

    /**
     * PagBank reads the person type as 1 (individual) / 2 (company) and would treat our "J"
     * as an individual. Only the checkout data is mapped; order and user meta keep F / J.
     */
    public static function map_type_for_pagbank($data) {
        if (is_array($data) && isset($data['billing_persontype'])) {
            $data['billing_persontype'] = self::is_company($data['billing_persontype']) ? '2' : '1';
        }
        return $data;
    }

    private static function is_company($value): bool {
        return in_array((string) $value, ['J', '2'], true);
    }

    private static function digits(string $v): string {
        return preg_replace('/\D/', '', $v) ?? '';
    }

    public static function validate(array $data, WP_Error $errors): void {
        $type = self::is_company($data['billing_persontype'] ?? 'F') ? 'J' : 'F';
        if ($type === 'F') {
            if (!self::valid_cpf(self::digits((string) ($data['billing_cpf'] ?? '')))) {
                $errors->add('billing_cpf_invalid', __('<strong>CPF</strong> is missing or invalid.', 'custom-account-fields'));
            }
        } elseif (!self::valid_cnpj(self::digits((string) ($data['billing_cnpj'] ?? '')))) {
            $errors->add('billing_cnpj_invalid', __('<strong>CNPJ</strong> is missing or invalid.', 'custom-account-fields'));
        }

        // A company needs its name, when the checkout has the company field at all.
        if ($type === 'J' && isset($data['billing_company']) && '' === trim((string) $data['billing_company'])) {
            $errors->add(
                'billing_company_required',
                __('Enter the <strong>company name</strong>.', 'custom-account-fields'),
                ['id' => 'billing_company']
            );
        }
    }

    /** Order meta is written explicitly so only the relevant document is stored. */
    public static function save_order_meta(int $order_id): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce.
        $type = (isset($_POST['billing_persontype']) && $_POST['billing_persontype'] === 'J') ? 'J' : 'F';
        $cpf  = self::digits(wp_unslash((string) ($_POST['billing_cpf'] ?? ''))); // phpcs:ignore
        $cnpj = self::digits(wp_unslash((string) ($_POST['billing_cnpj'] ?? ''))); // phpcs:ignore

        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }
        $order->update_meta_data('_billing_persontype', $type);
        $order->update_meta_data('_billing_cpf', $type === 'F' ? $cpf : '');
        $order->update_meta_data('_billing_cnpj', $type === 'J' ? $cnpj : '');
        $order->save();
    }

    public static function save_user_meta(int $customer_id, array $data): void {
        $type = self::is_company($data['billing_persontype'] ?? 'F') ? 'J' : 'F';
        update_user_meta($customer_id, 'billing_persontype', $type);
        update_user_meta($customer_id, 'billing_cpf', $type === 'F' ? self::digits((string) ($data['billing_cpf'] ?? '')) : '');
        update_user_meta($customer_id, 'billing_cnpj', $type === 'J' ? self::digits((string) ($data['billing_cnpj'] ?? '')) : '');
    }

    public static function toggle_script(): void {
        if (!function_exists('is_checkout') || !is_checkout()) {
            return;
        }
        ?>
        <script>
        (function () {
            function sync() {
                var t = document.getElementById('billing_persontype');
                if (!t) return;
                var j = t.value === 'J';
                var cpf = document.getElementById('billing_cpf_field');
                var cnpj = document.getElementById('billing_cnpj_field');
                if (cpf) cpf.style.display = j ? 'none' : '';
                if (cnpj) cnpj.style.display = j ? '' : 'none';
                var company = document.getElementById('billing_company_field');
                if (company) {
                    // The company name is only mandatory for companies: mark it like the other required fields.
                    company.classList.toggle('validate-required', j);
                    var optional = company.querySelector('.optional');
                    if (optional) optional.style.display = j ? 'none' : '';
                    var label = company.querySelector('label');
                    var mark = company.querySelector('.caf-required-mark');
                    if (j && label && !mark) {
                        mark = document.createElement('span');
                        mark.className = 'required caf-required-mark';
                        mark.setAttribute('aria-hidden', 'true');
                        mark.textContent = '*';
                        label.appendChild(mark);
                    } else if (!j && mark) {
                        mark.remove();
                    }
                }
            }
            document.addEventListener('change', function (e) {
                if (e.target && e.target.id === 'billing_persontype') sync();
            });
            document.addEventListener('DOMContentLoaded', sync);
            if (window.jQuery) jQuery(document.body).on('updated_checkout', sync);
        })();
        </script>
        <?php
    }

    private static function valid_cpf(string $d): bool {
        if (strlen($d) !== 11 || preg_match('/^(\d)\1{10}$/', $d)) {
            return false;
        }
        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($i = 0; $i < $t; $i++) {
                $sum += (int) $d[$i] * ($t + 1 - $i);
            }
            $r = $sum % 11;
            if ((int) $d[$t] !== ($r < 2 ? 0 : 11 - $r)) {
                return false;
            }
        }
        return true;
    }

    private static function valid_cnpj(string $d): bool {
        if (strlen($d) !== 14 || preg_match('/^(\d)\1{13}$/', $d)) {
            return false;
        }
        foreach ([12, 13] as $len) {
            $sum = 0;
            $pos = $len - 7;
            for ($i = $len; $i >= 1; $i--) {
                $sum += (int) $d[$len - $i] * $pos--;
                if ($pos < 2) {
                    $pos = 9;
                }
            }
            $r = $sum % 11;
            if ((int) $d[$len] !== ($r < 2 ? 0 : 11 - $r)) {
                return false;
            }
        }
        return true;
    }
}

add_action('plugins_loaded', ['Custom_Account_Fields_Checkout_Documents', 'init'], 20);
