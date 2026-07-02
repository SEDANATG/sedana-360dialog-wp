<?php
/**
 * @wordpress-plugin
 * Plugin Name:       Sedana 360dialog
 * Plugin URI:        https://github.com/adevou/flowelect
 * Description:       WordPress admin bridge for the Sedana 360dialog WhatsApp Business API service.
 * Version:           1.0.0
 * Author:            Adevou Fera EKPEH
 * License:           GPL-2.0+
 * Text Domain:       sedana-360dialog
 */

if (!defined('WPINC')) {
    die;
}

define('SEDANA_360DIALOG_NAMESPACE', 'sedana-360dialog/v1');

function sedana_360dialog_default_service_url(): string {
    return defined('SEDANA_360DIALOG_SERVICE_URL') ? SEDANA_360DIALOG_SERVICE_URL : 'http://dialog360:3031';
}

function sedana_360dialog_service_url(): string {
    return rtrim((string) get_option('message_settings_360dialog_service_url', sedana_360dialog_default_service_url()), '/');
}

function sedana_360dialog_secret(): string {
    if (defined('SEDANA_360DIALOG_API_SECRET')) {
        return (string) SEDANA_360DIALOG_API_SECRET;
    }
    return (string) get_option('message_settings_360dialog_api_secret', '');
}

function sedana_360dialog_request(string $method, string $path, array $body = null) {
    $secret = sedana_360dialog_secret();
    if ($secret === '') {
        return new WP_Error('sedana_360dialog_missing_secret', '360dialog API secret is not configured.');
    }

    $args = array(
        'method'  => strtoupper($method),
        'timeout' => 20,
        'headers' => array(
            'Content-Type' => 'application/json',
            'X-Sedana-360dialog-Secret' => $secret,
        ),
    );

    if ($body !== null) {
        $args['body'] = wp_json_encode($body);
    }

    $response = wp_remote_request(sedana_360dialog_service_url() . $path, $args);
    if (is_wp_error($response)) {
        return $response;
    }

    $decoded = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($decoded)) {
        $decoded = array('raw' => wp_remote_retrieve_body($response));
    }

    $decoded['_http_status'] = wp_remote_retrieve_response_code($response);
    return $decoded;
}

function sedana_360dialog_inbound_webhook_url(): string {
    $custom = trim((string) get_option('message_settings_360dialog_inbound_webhook_url', ''));
    if ($custom !== '') {
        return $custom;
    }
    $public_base = rtrim((string) (defined('WP_HOME') ? WP_HOME : get_option('hcte_wp_public_url', '')), '/');
    if ($public_base !== '') {
        return $public_base . '/sedana-360dialog/webhook/inbound';
    }
    return sedana_360dialog_service_url() . '/webhook/inbound';
}

add_action('admin_menu', function () {
    add_submenu_page(
        'hcte-settings',
        'Sedana 360dialog',
        'Sedana 360dialog',
        'manage_options',
        'sedana-360dialog',
        'sedana_360dialog_render_admin_page'
    );
}, 41);

add_action('admin_init', function () {
    register_setting('sedana_360dialog_settings', 'message_settings_whatsapp_driver');
    register_setting('sedana_360dialog_settings', 'message_settings_360dialog_service_url');
    register_setting('sedana_360dialog_settings', 'message_settings_360dialog_api_secret');
    register_setting('sedana_360dialog_settings', 'message_settings_360dialog_inbound_webhook_url');
    register_setting('sedana_360dialog_settings', 'hcte_360dialog_webhook_token');
    register_setting('sedana_360dialog_settings', 'message_settings_360dialog_template_otp_name');
    register_setting('sedana_360dialog_settings', 'message_settings_360dialog_template_otp_language');
    register_setting('sedana_360dialog_settings', 'message_settings_360dialog_template_utility_name');
    register_setting('sedana_360dialog_settings', 'message_settings_360dialog_template_utility_language');
});

add_action('rest_api_init', function () {
    $permission = function () {
        return current_user_can('manage_options');
    };

    register_rest_route(SEDANA_360DIALOG_NAMESPACE, '/status', array(
        'methods' => 'GET',
        'callback' => function () {
            $result = sedana_360dialog_request('GET', '/status');
            if (is_wp_error($result)) {
                return new WP_REST_Response(array('ok' => false, 'error' => $result->get_error_message()), 500);
            }
            return new WP_REST_Response($result, 200);
        },
        'permission_callback' => $permission,
    ));

    register_rest_route(SEDANA_360DIALOG_NAMESPACE, '/webhook-config', array(
        'methods' => 'GET',
        'callback' => function () {
            $result = sedana_360dialog_request('GET', '/webhook/config');
            if (is_wp_error($result)) {
                return new WP_REST_Response(array('ok' => false, 'error' => $result->get_error_message()), 500);
            }
            return new WP_REST_Response($result, 200);
        },
        'permission_callback' => $permission,
    ));

    register_rest_route(SEDANA_360DIALOG_NAMESPACE, '/configure-webhook', array(
        'methods' => 'POST',
        'callback' => function (WP_REST_Request $request) {
            $url = (string) $request->get_param('url');
            if ($url === '') {
                $url = sedana_360dialog_inbound_webhook_url();
            }
            $result = sedana_360dialog_request('POST', '/webhook/configure', array('url' => $url));
            if (is_wp_error($result)) {
                return new WP_REST_Response(array('ok' => false, 'error' => $result->get_error_message()), 500);
            }
            return new WP_REST_Response($result, 200);
        },
        'permission_callback' => $permission,
    ));

    register_rest_route(SEDANA_360DIALOG_NAMESPACE, '/session', array(
        'methods' => 'GET',
        'callback' => function (WP_REST_Request $request) {
            $phone = (string) $request->get_param('phone');
            if ($phone === '' || !function_exists('sedana_wa_session_status')) {
                return new WP_REST_Response(array('ok' => false, 'error' => 'missing_phone'), 400);
            }
            return new WP_REST_Response(array(
                'ok' => true,
                'session' => sedana_wa_session_status($phone),
            ), 200);
        },
        'permission_callback' => $permission,
    ));

    register_rest_route(SEDANA_360DIALOG_NAMESPACE, '/test', array(
        'methods' => 'POST',
        'callback' => function (WP_REST_Request $request) {
            $to = (string) $request->get_param('to');
            $message = (string) $request->get_param('message');
            if ($to === '' || $message === '') {
                return new WP_REST_Response(array('ok' => false, 'error' => 'missing_to_or_message'), 400);
            }
            if (!function_exists('sedana_send_whatsapp')) {
                return new WP_REST_Response(array('ok' => false, 'error' => 'sedana_sms_not_loaded'), 500);
            }
            $raw = sedana_send_whatsapp($to, $message);
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                $decoded = array('raw' => $raw);
            }
            return new WP_REST_Response($decoded, 200);
        },
        'permission_callback' => $permission,
    ));
});

function sedana_360dialog_render_admin_page(): void {
    if (!current_user_can('manage_options')) {
        return;
    }

    $driver = get_option('message_settings_whatsapp_driver', '360dialog');
    $service_url = get_option('message_settings_360dialog_service_url', sedana_360dialog_default_service_url());
    $secret = get_option('message_settings_360dialog_api_secret', '');
    $webhook_token = get_option('hcte_360dialog_webhook_token', '');
    $inbound_url = sedana_360dialog_inbound_webhook_url();
    $rest_base = esc_url_raw(rest_url(SEDANA_360DIALOG_NAMESPACE));
    $nonce = wp_create_nonce('wp_rest');
    ?>
    <div class="wrap">
        <h1>Sedana 360dialog WhatsApp</h1>
        <p>Transport officiel WhatsApp Business API via 360dialog. Remplace Baileys pour la production.</p>

        <form method="post" action="options.php" style="max-width: 760px;">
            <?php settings_fields('sedana_360dialog_settings'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="message_settings_whatsapp_driver">Transport WhatsApp</label></th>
                    <td>
                        <select id="message_settings_whatsapp_driver" name="message_settings_whatsapp_driver">
                            <option value="360dialog" <?php selected($driver, '360dialog'); ?>>360dialog (recommandé)</option>
                            <option value="ultramsg" <?php selected($driver, 'ultramsg'); ?>>UltraMsg</option>
                            <option value="baileys" <?php selected($driver, 'baileys'); ?>>Baileys (legacy)</option>
                        </select>
                        <p class="description">360dialog utilise l'API officielle Meta — pas de scan QR, conforme pour la production.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="message_settings_360dialog_service_url">URL service 360dialog</label></th>
                    <td>
                        <input id="message_settings_360dialog_service_url" type="url" class="regular-text" name="message_settings_360dialog_service_url" value="<?php echo esc_attr($service_url); ?>" placeholder="http://dialog360:3031" />
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="message_settings_360dialog_api_secret">Secret API 360dialog</label></th>
                    <td>
                        <input id="message_settings_360dialog_api_secret" type="password" class="regular-text" name="message_settings_360dialog_api_secret" value="<?php echo esc_attr($secret); ?>" autocomplete="new-password" />
                        <p class="description">Doit correspondre à DIALOG360_API_SECRET dans le service Node.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="message_settings_360dialog_inbound_webhook_url">URL webhook entrant (public)</label></th>
                    <td>
                        <input id="message_settings_360dialog_inbound_webhook_url" type="url" class="regular-text" name="message_settings_360dialog_inbound_webhook_url" value="<?php echo esc_attr(get_option('message_settings_360dialog_inbound_webhook_url', '')); ?>" placeholder="<?php echo esc_attr($inbound_url); ?>" />
                        <p class="description">URL HTTPS publique que 360dialog appellera. Laissez vide pour utiliser le service interne (<code><?php echo esc_html($inbound_url); ?></code>) via tunnel/proxy.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="hcte_360dialog_webhook_token">Token webhook WordPress</label></th>
                    <td>
                        <input id="hcte_360dialog_webhook_token" type="password" class="regular-text" name="hcte_360dialog_webhook_token" value="<?php echo esc_attr($webhook_token); ?>" autocomplete="new-password" />
                        <p class="description">Doit correspondre à WORDPRESS_WEBHOOK_TOKEN dans le service Node (signature HMAC vers WordPress).</p>
                    </td>
                </tr>
            </table>

            <h2>Fenêtre 24h &amp; templates (hors session)</h2>
            <p class="description">Les messages libres (texte, image) ne partent que si l'utilisateur a écrit dans les dernières 24h. Sinon, un template approuvé 360dialog (OTP / utility CTA) est utilisé automatiquement.</p>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="message_settings_360dialog_template_otp_name">Template OTP (auth)</label></th>
                    <td>
                        <input id="message_settings_360dialog_template_otp_name" type="text" class="regular-text" name="message_settings_360dialog_template_otp_name" value="<?php echo esc_attr(get_option('message_settings_360dialog_template_otp_name', '')); ?>" placeholder="hcte_otp" />
                        <p class="description">Template d'authentification Meta avec bouton CTA (code OTP en variable).</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="message_settings_360dialog_template_otp_language">Langue template OTP</label></th>
                    <td>
                        <input id="message_settings_360dialog_template_otp_language" type="text" class="regular-text" name="message_settings_360dialog_template_otp_language" value="<?php echo esc_attr(get_option('message_settings_360dialog_template_otp_language', 'fr')); ?>" />
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="message_settings_360dialog_template_utility_name">Template utility / CTA</label></th>
                    <td>
                        <input id="message_settings_360dialog_template_utility_name" type="text" class="regular-text" name="message_settings_360dialog_template_utility_name" value="<?php echo esc_attr(get_option('message_settings_360dialog_template_utility_name', '')); ?>" placeholder="hcte_notification" />
                        <p class="description">Template utility avec une variable corps <code>{{1}}</code> pour les messages hors fenêtre 24h.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="message_settings_360dialog_template_utility_language">Langue template utility</label></th>
                    <td>
                        <input id="message_settings_360dialog_template_utility_language" type="text" class="regular-text" name="message_settings_360dialog_template_utility_language" value="<?php echo esc_attr(get_option('message_settings_360dialog_template_utility_language', 'fr')); ?>" />
                    </td>
                </tr>
            </table>
            <?php submit_button('Enregistrer'); ?>
        </form>

        <hr />

        <div id="sedana-360dialog-admin" data-rest-base="<?php echo esc_attr($rest_base); ?>" data-nonce="<?php echo esc_attr($nonce); ?>">
            <h2>État du service</h2>
            <p><strong>Statut :</strong> <span data-role="status">Chargement...</span></p>
            <p><strong>Numéro :</strong> <span data-role="user">-</span></p>
            <p>
                <button type="button" class="button" data-action="refresh">Rafraîchir</button>
                <button type="button" class="button button-primary" data-action="configure-webhook">Configurer webhook 360dialog</button>
            </p>

            <h2>Test d'envoi</h2>
            <p><strong>Fenêtre 24h :</strong> <span data-role="session">—</span></p>
            <p>
                <input type="text" data-role="test-to" class="regular-text" placeholder="+22890000000" />
            </p>
            <p>
                <textarea data-role="test-message" class="large-text" rows="3">Test WhatsApp depuis Sedana 360dialog</textarea>
            </p>
            <p>
                <button type="button" class="button button-primary" data-action="test">Envoyer test</button>
            </p>
            <pre data-role="result" style="max-width:760px;white-space:pre-wrap;background:#f6f7f7;border:1px solid #dcdcde;padding:12px;"></pre>
        </div>
    </div>
    <script>
    (function () {
        const root = document.getElementById('sedana-360dialog-admin');
        if (!root) return;

        const restBase = root.dataset.restBase;
        const nonce = root.dataset.nonce;
        const statusEl = root.querySelector('[data-role="status"]');
        const userEl = root.querySelector('[data-role="user"]');
        const sessionEl = root.querySelector('[data-role="session"]');
        const testToEl = root.querySelector('[data-role="test-to"]');
        const resultEl = root.querySelector('[data-role="result"]');

        async function api(path, options = {}) {
            const response = await fetch(restBase + path, {
                ...options,
                headers: {
                    'Content-Type': 'application/json',
                    'X-WP-Nonce': nonce,
                    ...(options.headers || {})
                }
            });
            const data = await response.json();
            if (!response.ok) throw data;
            return data;
        }

        function showResult(data) {
            resultEl.textContent = JSON.stringify(data, null, 2);
        }

        async function refreshSession() {
            const phone = testToEl.value.trim();
            if (!phone) {
                sessionEl.textContent = 'saisir un numéro';
                return;
            }
            try {
                const data = await api('/session?phone=' + encodeURIComponent(phone));
                const session = data.session || {};
                if (session.open) {
                    const mins = Math.ceil((session.seconds_remaining || 0) / 60);
                    sessionEl.textContent = 'ouverte (~' + mins + ' min restantes)';
                } else {
                    sessionEl.textContent = 'fermée — template requis';
                }
            } catch (error) {
                sessionEl.textContent = 'inconnue';
            }
        }

        async function refresh() {
            const status = await api('/status');
            statusEl.textContent = status.state || 'unknown';
            userEl.textContent = status.user && status.user.id ? status.user.id : '-';
            await refreshSession();
        }

        root.addEventListener('click', async function (event) {
            const action = event.target && event.target.dataset ? event.target.dataset.action : '';
            if (!action) return;

            try {
                if (action === 'refresh') await refresh();
                if (action === 'configure-webhook') {
                    showResult(await api('/configure-webhook', { method: 'POST', body: '{}' }));
                }
                if (action === 'test') {
                    showResult(await api('/test', {
                        method: 'POST',
                        body: JSON.stringify({
                            to: root.querySelector('[data-role="test-to"]').value,
                            message: root.querySelector('[data-role="test-message"]').value
                        })
                    }));
                }
                await refresh();
            } catch (error) {
                showResult(error);
            }
        });

        testToEl.addEventListener('change', function () { refreshSession().catch(function () {}); });
        testToEl.addEventListener('blur', function () { refreshSession().catch(function () {}); });

        refresh().catch(showResult);
    }());
    </script>
    <?php
}