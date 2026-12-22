<?php

/**
 * @link              https://seowriting.ai/
 * @since             1.1.8
 * @package           SEOWriting
 *
 * @wordpress-plugin
 * Plugin Name:       SEO WRITING
 * Description:       Create articles for SEO and AI Search, add internal links with semantic search, and auto-publish or schedule posts on WordPress.
 * Version:           1.17.0
 * Author:            SEO WRITING
 * Author URI:        https://seowriting.ai/?utm_source=wp_plugin
 * License:           GPL-2.0 or later
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       seowriting
 * Domain Path:       /languages
 */

// If this file is called directly, abort.
defined('WPINC') || exit;

if (class_exists('SEOWriting')) {
    // Another copy of the plugin is on, in a folder with another name (an archive that was unpacked by hand): WordPress does
    // not update it, and this copy could not even be activated ("Cannot redeclare ..."). Loaded now only to be activated:
    // the other copy is switched off without its deactivation hook, so the connection, kept in the options, stays
    register_activation_hook(__FILE__, function () {
        $others = [];
        foreach ((array)get_option('active_plugins', []) as $file) {
            if (is_string($file) && (basename($file) === 'seowriting.php') && ($file !== plugin_basename(__FILE__))) {
                $others[] = $file;
            }
        }
        if (count($others) > 0) {
            deactivate_plugins($others, true);
        }
    });
    return;
}

include_once __DIR__ . '/utils.php';

if (!class_exists('SEOWriting')) {
    class SEOWriting
    {
        public $plugin_slug;
        public $plugin_path;
        public $version = '1.17.0';
        /**
         * @var \SEOWriting\APIClient|null
         */
        private $api_client = null;
        private $settings = null;
        private $log_file = __DIR__ . '/log.php';
        private $css_file = __DIR__ . '/style.css';
        private $default_css_file = __DIR__ . '/default.css';

        const SETTINGS_CSS_KEY = "seowriting_css";
        const SETTINGS_CSS_HASH_KEY = "seowriting_css_hash";
        const SETTINGS_GENERATOR_NAME = 'seowriting';
        const SETTINGS_GENERATOR_NAME_KEY = 'seowriting_generator';
        const SETTINGS_GENERATOR_PAGE_TYPE = 'seowriting_page_type';
        const SETTINGS_INIT = 'seowriting_init';
        const SETTINGS_KEY = 'seowriting_settings';
        const SETTINGS_PLUGIN_NAME_KEY = 'seowriting_plugin_name';
        const SETTINGS_PLUGIN_VERSION_KEY = 'seowriting_plugin_version';
        const SETTINGS_ACTIVATION_REDIRECT = 'seowriting_activation_redirect';
        const CRON_REPORT_VERSION = 'seowriting_report_version';
        const REST_VERSION = 1;
        const MB_ENCODING = 'UTF-8';

        const SCHEMA_TYPE_JSON = 'json';
        const SCHEMA_TYPE_MICRODATA = 'microdata';
        const SCHEMA_TYPE_OFF = 'off';

        const SEOWRITING_PHP = 'seowriting.php';
        const WEBP_QUALITY = 82; // the quality WordPress gives JPEG sizes

        public function __construct()
        {

            $previous = null;
            $previous = set_exception_handler(function ($e) use (&$previous) {
                $record = [
                    'type' => 'exceptionHandler',
                    'message' => $e->getMessage(),
                    'code' => $e->getCode(),
                    'backtrace' => []
                ];
                foreach ($e->getTrace() as $item) {
                    if (isset($item['file'])) {
                        $file = $item['file'];
                    } else {
                        $file = 'unknown';
                    }
                    if (isset($item['line'])) {
                        $line = $item['line'];
                    } else {
                        $line = -1;
                    }
                    $record['backtrace'][] = [
                        $file,
                        $line
                    ];
                }
                $this->writeLog($record);
                // the error goes on as if this handler were not here: the site shows the error page of WordPress (HTTP 500)
                // and writes its log. Swallowed here, a failure of any plugin was an empty page with HTTP 200
                if (is_callable($previous)) {
                    call_user_func($previous, $e);
                    return;
                }
                // thrown again from the handler it is an uncaught error for PHP. No restore_exception_handler() here: PHP has
                // already taken this handler off for the time of the call, and that would put it back, without an end
                throw $e;
            });

            $this->plugin_slug = plugin_basename(__DIR__);
            $this->plugin_path = plugin_dir_path(__FILE__);

            if (is_admin()) {
                $this->adminPages();
                add_filter('plugin_action_links_' . plugin_basename($this->plugin_path . self::SEOWRITING_PHP), [$this, 'adminSettingsLink']);
                add_action('admin_init', [$this, 'redirectAfterActivation']);

                register_deactivation_hook(__FILE__, [$this, 'deactivate']);
                register_activation_hook(__FILE__, [$this, 'onActivation']);
            }

            if (wp_doing_ajax()) {
                add_action('wp_ajax_seowriting-notify', [$this, 'ajaxWebhook']);
                add_action('wp_ajax_nopriv_seowriting-notify', [$this, 'ajaxWebhook']);
            }

            add_action('rest_api_init', [$this, 'initRest']);
            // no global wp_kses_allowed_html filter: the extra tags of ksesAllowedHtml() are added only while
            // a post from the signed webhook is saved (withImportKses()), never for comments, widgets or other posts

            add_filter('the_content', [$this, 'onContent'], 20);
            add_action("wp_head", [$this, 'printJSONLD'], 20);

            add_action('upgrader_process_complete', [$this, 'onUpdate'], 10, 2);

            add_action('requests-requests.before_parse', [$this, 'onAfterRequest'], 10, 6);
            add_action('plugins_loaded', [$this, 'onPluginsLoaded']);

            add_action('init', [$this, 'onInit']);
            add_action(self::CRON_REPORT_VERSION, [$this, 'reportVersion']);
        }

        public function onPluginsLoaded()
        {
            /** @phpstan-ignore-next-line */
            $pluginName = (string)get_option(self::SETTINGS_PLUGIN_NAME_KEY);
            if (strlen($pluginName) > 0 && $pluginName !== basename(__DIR__)) {
                include_once __DIR__ . '/classes/settings-form.php';
                $form = new \SEOWriting\SettingsForm($this);
                $form->rename_plugin($pluginName);
            }
        }

        /**
         * WordPress calls the activation hook with one argument, "for the whole network": false for a usual site. Given to
         * activate() as $redirect it switched the redirect to the settings page off
         * @param mixed $network_wide
         * @return void
         */
        public function onActivation($network_wide = false)
        {
            // several plugins activated at once, a request without a browser: nobody is taken to our page
            $alone = !isset($_GET['activate-multi']) && !(isset($_POST['checked']) && is_array($_POST['checked']) && (count($_POST['checked']) > 1));
            $this->activate(!$network_wide && $alone && !wp_doing_ajax() && !$this->isConnected());
        }

        public function activate($redirect = true)
        {
            update_option(self::SETTINGS_PLUGIN_VERSION_KEY, $this->version);
            $this->setCSS($this->readCSS());
            if ($redirect) {
                add_option(self::SETTINGS_ACTIVATION_REDIRECT, true, '', 'no');
            }
        }

        public function redirectAfterActivation()
        {
            if (is_network_admin() || !get_option(self::SETTINGS_ACTIVATION_REDIRECT)) {
                return;
            }
            // admin_init runs for admin-ajax.php and admin-post.php too, also without a user: a request of SEO WRITING that comes
            // there right after the activation got this redirect instead of its answer
            if (wp_doing_ajax() || !current_user_can('manage_options')) {
                return;
            }

            delete_option(self::SETTINGS_ACTIVATION_REDIRECT);
            wp_safe_redirect($this->getPageUrl('seowriting-setting'));
            exit;
        }

        /**
         * @return string
         */
        private function readCSS()
        {
            return (string)(is_readable($this->css_file) ? @file_get_contents($this->css_file) : (is_readable($this->default_css_file) ? @file_get_contents($this->default_css_file) : ''));
        }

        public function onAfterRequest(&$response, $url, $headers, $data, $type, $options)
        {
            if (strpos($url, 'seowriting') === false || strpos($url, '.zip') === false) {
                return;
            }
            if (
                !is_array($options)
                || !isset($options['filename'])
                || !is_string($options['filename'])
                || !is_readable($options['filename'])
            ) {
                return;
            }
            if (!class_exists('ZipArchive')) {
                return;
            }
            /** @phpstan-ignore-next-line */
            $pluginName = (string)get_option(self::SETTINGS_PLUGIN_NAME_KEY);
            if (strlen($pluginName) === 0) {
                return;
            }

            $filename = $options['filename'];
            $tmpDir = sys_get_temp_dir() . '/' . uniqid('seowriting_');
            $fs = seowriting_util_get_filesystem();
            $fs->mkdir($tmpDir);
            $newDir = $tmpDir . '/' . $pluginName;
            $zip = new ZipArchive();
            if ($zip->open($filename)) {
                $zip->extractTo($tmpDir);
                $zip->close();
                $fs->move($tmpDir . '/seowriting/', $newDir);
                $resultFile = $tmpDir . '/' . basename($filename);
                $result = new ZipArchive();
                if ($result->open($resultFile, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
                    $result->addEmptyDir($pluginName);
                    seowriting_util_add_file_to_zip($newDir, $result, $pluginName);
                    $result->close();
                    copy($resultFile, $filename);
                    seowriting_util_delete_dir($tmpDir);
                }
            }
        }

        /**
         * @param $upgrader_object
         * @param $options
         * @return bool
         */
        public function onUpdate($upgrader_object, $options)
        {
            if (
                !is_array($options)
                || !isset($options['action'])
                || $options['action'] !== 'update'
                || !isset($options['type'])
                || $options['type'] !== 'plugin'
                || !isset($options['plugins'])
                || !is_array($options['plugins'])
                || !isset($options['plugins'][0])
            ) {
                return false;
            }
            foreach ($options['plugins'] as $plugin) {
                if (is_string($plugin) && strpos($plugin, 'seowriting.php') !== false) {
                    update_option(self::SETTINGS_INIT, true);
                    return true;
                }
            }

            return false;
        }

        public function onInit()
        {
            if (!get_option(self::SETTINGS_INIT)) {
                $this->afterOtherUpdate();
                return;
            }
            delete_option(self::SETTINGS_INIT);
            $this->activate(false);
            $this->getAPIClient()->update($this->version);
        }

        /**
         * The files were replaced without the button "Update now": an automatic update, "Upload plugin -> Replace current",
         * WP-CLI, a copy over SFTP. onUpdate() does not hear these, and with the old files style.css (made by activate())
         * is gone: Super Page articles lost their look. The version kept in the options tells it. SEO WRITING gets the new
         * version from WP-Cron: this runs at the request of a visitor, who must not wait for our server
         * @return void
         */
        private function afterOtherUpdate()
        {
            /** @phpstan-ignore-next-line */
            if ((string)get_option(self::SETTINGS_PLUGIN_VERSION_KEY) === $this->version) {
                return;
            }
            $this->activate(false);
            if ($this->isConnected() && !wp_next_scheduled(self::CRON_REPORT_VERSION)) {
                wp_schedule_single_event(time(), self::CRON_REPORT_VERSION);
            }
        }

        /**
         * WP-Cron, after afterOtherUpdate()
         * @return void
         */
        public function reportVersion()
        {
            if ($this->isConnected()) {
                $this->getAPIClient()->update($this->version);
            }
        }

        /**
         * Runs $callback with the extra tags of ksesAllowedHtml() in the 'post' KSES context, then removes them.
         * The content of the webhook is saved without a logged-in user, so core's content_save_pre KSES filter
         * also sanitises it with the 'post' list: the tags must be there during the save, and only then.
         *
         * @template T
         * @param callable(): T $callback
         * @return T
         */
        private function withImportKses($callback)
        {
            add_filter('wp_kses_allowed_html', [$this, 'ksesAllowedHtml'], 10, 2);
            try {
                return $callback();
            } finally {
                remove_filter('wp_kses_allowed_html', [$this, 'ksesAllowedHtml'], 10);
            }
        }

        /**
         * Tags of the content imported from SEOWriting. Hooked only through withImportKses().
         * No on* event handler attributes: they are JavaScript.
         *
         * @param array<string, mixed> $allowed
         * @param mixed $context
         * @return array<string, mixed>
         */
        public function ksesAllowedHtml($allowed, $context)
        {
            if (!is_array($context) && ($context === 'post')) {
                $allowed['a']['rel'] = true;
                $allowed['a']['target'] = true;
                $allowed['div']['itemscope'] = true;
                $allowed['div']['itemprop'] = true;
                $allowed['div']['itemtype'] = true;
                $allowed['h3']['itemprop'] = true;
                $allowed['iframe'] = [
                    'src' => true,
                    'height' => true,
                    'width' => true,
                    'frameborder' => true,
                    'allowfullscreen' => true,
                    'allow' => true,
                    'loading' => true,
                    'referrerpolicy' => true,
                    'sandbox' => true,
                    'title' => true,
                    'class' => true
                ];
                $allowed['input'] = [
                    'class' => true,
                    'placeholder' => true,
                    'type' => true
                ];
                $allowed['option'] = [
                    'class' => true
                ];
                $allowed['select'] = [
                    'class' => true
                ];
                $allowed['textarea'] = [
                    'class' => true,
                    'placeholder' => true
                ];
            }
            return $allowed;
        }

        public function initRest()
        {
            register_rest_route($this->getRestNamespace(), '/webhook', [
                'methods' => 'POST',
                'callback' => [$this, 'restWebhook'],
                'permission_callback' => '__return_true'
            ]);
            register_rest_route($this->getRestNamespace(), '/log', [
                'methods' => 'POST',
                'callback' => [$this, 'restLog'],
                'permission_callback' => '__return_true'
            ]);
        }

        public function getRestNamespace()
        {
            return 'seowriting/v' . self::REST_VERSION;
        }

        /**
         * @param WP_REST_Request<array<string, mixed>> $request
         * @return WP_REST_Response|WP_Error
         */
        public function restLog($request)
        {
            $res = [];
            $post = $request->get_json_params();
            $settings = $this->getSettings();
            $client = $this->getAPIClient();
            if (isset($settings['secret'])
                && isset($post['sign'])
                && $client->checkSign($post, $settings['secret'])
                && is_readable($this->log_file)
            ) {
                // @phpstan-ignore-next-line
                $res = json_decode('[' . str_replace("}\n", "},", trim(explode('?>', @file_get_contents($this->log_file))[1])) . ']', true);
            }
            return new WP_REST_Response($res, is_array($res) && count($res) > 0 ? 200 : 400);
        }

        /**
         * @param WP_REST_Request<array<string, mixed>> $request
         * @return WP_REST_Response|WP_Error
         */
        public function restWebhook($request)
        {

            $rs = $request->has_valid_params();
            if (is_wp_error($rs)) {
                $this->writeLog([
                    'type' => 'restWebhookValidation',
                    'data' => $rs->get_error_messages(),
                ]);
                return new WP_REST_Response(['message' => $rs->get_error_messages()], 400);
            }

            // WP 4.9 compatibility, do not edit
            $contentType = $request->get_content_type();
            if (!is_array($contentType) || !isset($contentType['value']) || $contentType['value'] !== 'application/json') {
                $error = 'Wrong Content-Type: ' . (isset($contentType['value']) ? $contentType['value'] : '');

                $this->writeLog([
                    'type' => 'restWebhookContentType',
                    'message' => $error,
                ]);
                return new WP_REST_Response(['message' => $error], 400);
            }

            $ret = $this->webhook($request->get_json_params());
            return is_array($ret)
                ? new WP_REST_Response($ret)
                : new WP_REST_Response([
                    'message' => 'You do not have permission to access this resource.',
                ], 400);

        }

        public function adminSettingsLink($links)
        {
            array_unshift($links,
                '<a href="' . esc_url($this->getPageUrl('seowriting-setting')) . '">Settings</a>'
            );
            return $links;
        }

        public function getPageUrl($page)
        {
            $args = ['page' => $page];

            return add_query_arg($args, admin_url('options-general.php'));
        }

        public function getSettings()
        {
            if (is_null($this->settings)) {
                $this->settings = get_option(self::SETTINGS_KEY, []);
                if (!is_array($this->settings)) {
                    $this->settings = [];
                }
            }
            return $this->settings;
        }

        public function setSettings($data)
        {
            $modified = false;
            foreach ($data as $k => $v) {
                if (is_null($v)) {
                    if (isset($this->settings[$k])) {
                        unset($this->settings[$k]);
                        $modified = true;
                    }
                } elseif (!isset($this->settings[$k]) || ($this->settings[$k] !== $v)) {
                    $this->settings[$k] = $v;
                    $modified = true;
                }
            }

            if ($modified) {
                if (count($this->settings) > 0) {
                    update_option(self::SETTINGS_KEY, $this->settings);
                } else {
                    delete_option(self::SETTINGS_KEY);
                }
            }
        }

        public function deleteSettings()
        {
            $this->settings = [];

            delete_option(self::SETTINGS_KEY);
            delete_option(self::SETTINGS_PLUGIN_NAME_KEY);
        }

        /**
         * @return bool
         */
        public function isConnected()
        {
            $settings = $this->getSettings();
            return !empty($settings['api_key']);
        }

        public function connect($params)
        {
            return $this->getAPIClient()->connect($params);
        }

        public function disconnect()
        {
            return $this->getAPIClient()->disconnect();
        }

        private function getWebhookData()
        {
            $post = @file_get_contents('php://input');
            if (!empty($post)) {
                $_data = @json_decode($post, true);
                if (is_array($_data)) {
                    return $_data;
                }
            }
            return [];
        }

        public function rename($data)
        {
            return $this->getAPIClient()->rename($data);
        }

        /**
         * @param array<string, string> $post
         * @return array<string, string>|null
         */
        private function webhook($post)
        {
            $settings = $this->getSettings();

            if (isset($settings['secret']) && isset($post['sign'])) {
                $client = $this->getAPIClient();
                if ($client->checkSign($post, $settings['secret'])) {
                    $action = isset($post['action']) ? sanitize_text_field($post['action']) : '';
                    $ret = [
                        'result' => 0,
                        'version' => $this->version,
                    ];

                    // Only signed requests reach this map. Older builds do not
                    // recognise these actions after a downgrade during an edit.
                    $verified = [
                        'safe_patch_post' => 'patch_post',
                        'safe_patch_head' => 'patch_head',
                        'safe_patch_elementor' => 'patch_elementor',
                        'safe_undo_patch' => 'undo_patch',
                        'safe_undo_elementor' => 'undo_elementor',
                    ];
                    if (isset($verified[$action])) {
                        $action = $verified[$action];
                    }
                    if ($action === 'get_edit_support') {
                        $rs = ['result' => 1] + $this->editSupport();
                    } elseif ($action === 'post') {
                        $rs = $this->withImportKses(function () use ($settings, $post) {
                            return $this->publishPost($settings['user_id'], $post);
                        });
                    } elseif (($action === 'connect') && isset($post['api_key'])) {
                        $this->setSettings([
                            'api_key' => sanitize_text_field($post['api_key']),
                        ]);
                        $rs = [
                            'result' => 1,
                            'categories' => $this->getCategories(),
                            'authors' => $this->getAuthors(),
                            'types' => $this->getPostTypes(),
                        ];
                    } elseif ($action === 'disconnect') {
                        $this->deleteSettings();
                        $rs = [
                            'result' => 1
                        ];
                    } elseif ($action === 'get_categories') {
                        $rs = [
                            'result' => 1,
                            'categories' => $this->getCategories(isset($post['page_type']) ? $post['page_type'] : 'post')
                        ];
                    } elseif ($action === 'get_authors') {
                        $rs = [
                            'result' => 1,
                            'authors' => $this->getAuthors()
                        ];
                    } elseif ($action === 'get_posts') {
                        $rs = [
                            'result' => 1,
                            'posts' => $this->getPosts(
                                intval(isset($post['page']) ? sanitize_text_field($post['page']) : '1'),
                                intval(isset($post['per_page']) ? sanitize_text_field($post['per_page']) : '50')
                            )
                        ];
                    } elseif ($action === 'get_post') {
                        $rs = [
                            'result' => 1,
                            'post' => $this->getPost(isset($post['post_id']) ? sanitize_text_field($post['post_id']) : '')
                        ];
                    } elseif ($action === 'get_changes') {
                        $rs = $this->getChanges($post);
                        if (!empty($rs['result'])) {
                            $rs += $this->editSupport();
                        }
                    } elseif ($action === 'get_post_slug') {
                        $rs = [
                            'result' => 1,
                            'slug' => get_permalink(intval($post['post_id']))
                        ];
                    } elseif ($action === 'get_version') {
                        $rs = [
                            'result' => 1,
                            'version' => $this->getVersion()
                        ];
                    } elseif ($action == 'get_meta') {
                        $rs = [
                            'result' => 1,
                            'authors' => $this->getAuthors(),
                            'categories' => $this->getCategories(isset($post['page_type']) ? $post['page_type'] : 'post'),
                            'types' => $this->getPostTypes(),
                            'version' => $this->getVersion()
                        ];
                    } elseif ($action === 'search_pages') {
                        $rs = [
                            'result' => 1,
                            'pages' => $this->searchPages(sanitize_text_field($post['q']), isset($post['limit']) ? intval($post['limit']) : 10)
                        ];
                    } elseif ($action === 'update_post') {
                        $rs = $this->withImportKses(function () use ($post) {
                            return $this->updatePost($post);
                        });
                    } elseif ($action === 'check_webp') {
                        $reason = $this->webpUnsupportedReason();
                        $rs = ($reason === '') ? [
                            'result' => 1,
                            'webp' => 1,
                        ] : [
                            'result' => 1,
                            'webp' => 0,
                            'reason' => $reason,
                        ];
                    } elseif ($action === 'set_css') {
                        $err = $this->setCSS(sanitize_text_field($post['css']));
                        $rs = [
                            'result' => strlen($err) > 0 ? 0 : 1,
                            'error' => $err,
                        ];
                    } elseif ($action === 'get_stat') {
                        include_once __DIR__ . '/../../../wp-admin/includes/plugin.php';
                        $plugins = [];
                        if (function_exists('get_plugins')) {
                            foreach (get_plugins() as $pluginFile => $settings) {
                                $plugins[] = [
                                    'name' => seowriting_util_escape(explode('/', $pluginFile)[0]),
                                    'version' => seowriting_util_escape($settings['Version']),
                                    'active' => is_plugin_active($pluginFile),
                                    'author_uri' => seowriting_util_escape($settings['AuthorURI'])
                                ];
                            }
                        }
                        $theme = wp_get_theme();
                        $rs = [
                            'result' => 1,
                            'stat' => [
                                'engine' => [
                                    'name' => 'wordpress',
                                    'version' => seowriting_util_escape(get_bloginfo('version')),
                                ],
                                'php' => [
                                    'version' => seowriting_util_escape(PHP_VERSION),
                                ],
                                'web_server' => [
                                    'name' => seowriting_util_escape(isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : 'Unknown'),
                                ],
                                'plugins' => $plugins,
                                'theme' => [
                                    'name' => $theme->get('Name'),
                                    'version' => $theme->get('Version'),
                                    'uri' => $theme->get('ThemeURI'),
                                ]
                            ]
                        ];
                    } elseif ($action === 'publish_once') {
                        $rs = $this->publishOnce($settings, $post);
                    } elseif ($action === 'patch_link') {
                        $rs = $this->lockedEdit('patchLink', $post);
                    } elseif ($action === 'patch_post') {
                        $rs = $this->lockedEdit('patchPost', $post);
                    } elseif ($action === 'undo_patch') {
                        $rs = $this->lockedEdit('undoPatch', $post);
                    } elseif ($action === 'get_op') {
                        $rs = $this->getOp($post);
                    } elseif ($action === 'get_elementor') {
                        $rs = $this->getElementor($post);
                    } elseif ($action === 'patch_elementor') {
                        $rs = $this->lockedEdit('patchElementor', $post);
                    } elseif ($action === 'undo_elementor') {
                        $rs = $this->lockedEdit('undoElementor', $post);
                    } elseif ($action === 'get_head') {
                        $rs = $this->getHead($post);
                    } elseif ($action === 'patch_head') {
                        $rs = $this->lockedEdit('patchHead', $post);
                    } else {
                        $rs = [
                            'error' => 'Plugin does not support this feature'
                        ];
                    }

                    return array_merge($ret, $rs);
                }
            }
            return null;
        }

        private function isDisabledSchema()
        {
            return get_option('sw_shema_type') === self::SCHEMA_TYPE_OFF;
        }

        public function ajaxWebhook()
        {
            $ret = $this->webhook($this->getWebhookData());
            if (is_array($ret)) {
                wp_send_json($ret);
            }
            exit();
        }

        /**
         * The FAQ block is put back as plain text (str_replace). With preg_replace() the block was the replacement string,
         * where "$20" means "matched group 20": "under $200" was stored as "under 0"
         * @param string $content
         * @return string
         */
        private function clearSchemaSection($content)
        {
            if (preg_match('#<section itemscope itemprop="mainEntity" itemtype="https://schema.org/FAQPage">(.*?)</section>#s', $content, $matches)) {
                $html = $matches[0];
                $html = str_replace('itemscope itemprop="mainEntity" itemtype="https://schema.org/FAQPage"', 'class="schema-section"', $html);
                $items = array(' itemscope', ' itemprop="mainEntity"', ' itemprop="text"', ' itemprop="name"', ' itemprop="acceptedAnswer"', ' itemtype="https://schema.org/Question"', ' itemtype="https://schema.org/Answer"');
                $html = str_replace($items, "", $html);
                $pos = strpos($content, $matches[0]);
                if ($pos !== false) {
                    $content = substr_replace($content, $html, $pos, strlen($matches[0]));
                }
            }

            return $content;
        }

        /**
         * @return bool
         */
        private function isJSONSchema()
        {
            return get_option('sw_shema_type') === self::SCHEMA_TYPE_JSON;
        }

        /**
         * @return bool
         */
        private function isMicrodataSchema()
        {
            return get_option('sw_shema_type') === self::SCHEMA_TYPE_MICRODATA;
        }

        public function printJSONLD()
        {
            if (!is_single() || !$this->isJSONSchema()) {
                return;
            }
            // WP 4.9 compatibility, do not edit
            $post = get_post(get_queried_object_id());
            if ($post instanceof WP_Post) {
                $content = $post->post_content;
            } else {
                return;
            }
            $qa = $this->qaList($content);
            if (!is_array($qa) || !isset($qa[1])) {
                return;
            }
            $questions = $qa[0];
            $answers = $qa[1];
            $count = count($questions);
            $items = '';
            for ($i = 0; $i < $count; $i++) {
                if (isset($answers[$i]) && isset($questions[$i])) {
                    $items .= '{'
                        . '"@type": "Question",'
                        . '"name": "' . esc_html($questions[$i]) . '",'
                        . '"acceptedAnswer": {'
                        . '"@type": "Answer",'
                        . '"text": "' . esc_html($answers[$i]) . '"'
                        . '}'
                        . '}';
                    if ($i != $count - 1) {
                        $items .= ',';
                    }
                }
            }
            echo '<script type="application/ld+json">'
                . '{'
                . '"@context": "https://schema.org",'
                . '"@type": "FAQPage",'
                . '"mainEntity": [' . $items . ']'
                . '}'
                . '</script>';
        }

        /**
         * @param string $html
         * @param bool $anyH3 true: questions may be <h3> with attributes (Super Page), false: plain <h3> only
         * @return array{array<int, string>, array<int, string>, string}|false
         */
        private function qaList($html, $anyH3 = true)
        {
            $h3 = $anyH3 ? '<h3[^>]*>' : '<h3>';
            if (preg_match('#<section class="schema-section">(.*?)</section>#s', $html, $matches)) {
                $title = '';
                $fhtml = $matches[1];
                if (preg_match('#<h2>(.*?)</h2>#s', $fhtml, $titles)) {
                    $title = $titles[1];
                    $fhtml = str_replace($titles[0], '', $fhtml);
                }
                $fhtml = strip_tags($fhtml, "<h3><p><b>");
                preg_match_all('#' . $h3 . '(.*?)</h3>#s', $fhtml, $questions);
                $questions = $questions[1];
                $answers = preg_split('#' . $h3 . '.*?</h3>#s', $fhtml) ?: [];
                array_shift($answers);
                foreach ($answers as $idx => $answer) {
                    $answers[$idx] = trim(str_replace(PHP_EOL, "", wp_strip_all_tags($answer)));
                }
                return [$questions, $answers, $title];
            }

            return false;
        }

        /**
         * Super Page FAQ: keeps the markup and classes of the section (they carry its styles)
         * and adds only the FAQPage microdata
         * @param string $content
         * @return string
         */
        private function addFaqMicrodata($content)
        {
            $result = preg_replace_callback('#<section class="schema-section">(.*?)</section>#s', function ($matches) {
                $html = str_replace(
                    ['<div class="faq-item">', '<h3 class="faq-question">'],
                    [
                        '<div class="faq-item" itemscope itemprop="mainEntity" itemtype="https://schema.org/Question">',
                        '<h3 class="faq-question" itemprop="name">',
                    ],
                    $matches[1]
                );
                $html = preg_replace(
                    [
                        '#<div class="faq-answer">(.*?)</div>#s',
                        '#<p class="faq-answer">(.*?)</p>#s',
                    ],
                    [
                        '<div class="faq-answer" itemscope itemprop="acceptedAnswer" itemtype="https://schema.org/Answer"><div itemprop="text">$1</div></div>',
                        '<p class="faq-answer" itemscope itemprop="acceptedAnswer" itemtype="https://schema.org/Answer"><span itemprop="text">$1</span></p>',
                    ],
                    $html
                );
                if (!is_string($html)) {
                    return $matches[0];
                }
                // never print half of the markup: every question needs its name and its answer
                $count = substr_count($html, 'itemtype="https://schema.org/Question"');
                if ($count === 0
                    || substr_count($html, 'itemprop="name"') !== $count
                    || substr_count($html, 'itemtype="https://schema.org/Answer"') !== $count
                ) {
                    return $matches[0];
                }
                return '<section itemscope itemtype="https://schema.org/FAQPage">' . $html . '</section>';
            }, $content, 1);

            return is_string($result) ? $result : $content;
        }

        private function addStyles($content)
        {
            if ((is_single() || is_page()) && get_post_meta((int)get_the_ID(), self::SETTINGS_GENERATOR_NAME_KEY, true) == self::SETTINGS_GENERATOR_NAME) {
                $css = $this->pageCSS();
                if ($css !== '') {
                    $content = str_replace('styled-container', 'styled-container-' . md5((string)microtime(true)), '<style>' . $css . '</style>' . $content);
                }
            }
            return $content;
        }

        /**
         * The CSS of our articles: style.css, and when it is not there (the folder of the plugin cannot be written) the copy
         * in the options, then the CSS that comes with the plugin
         * @return string
         */
        private function pageCSS()
        {
            if (is_readable($this->css_file)) {
                return $this->readCSS();
            }
            $css = get_option(self::SETTINGS_CSS_KEY);
            return (is_string($css) && ($css !== '')) ? $css : $this->readCSS();
        }

        public function onContent($content)
        {
            if (!is_single() && !is_page()) {
                return $content;
            }
            if ($this->isJSONSchema()) {
                return $this->addStyles($content);
            }
            // Super Page FAQ keeps its own markup: its classes carry the styles
            $isSuperPage = preg_match('#<section class="schema-section">(.*?)</section>#s', $content, $section)
                && strpos($section[1], '<div class="faq-item">') !== false
                && strpos($section[1], '<h3 class="faq-question">') !== false;
            $qa = $this->qaList($content, $isSuperPage);
            if (!isset($qa[2]) || !isset($qa[0][0]) || !isset($qa[1][0])) {
                return $this->addStyles($content);
            }
            $questions = $qa[0];
            $answers = $qa[1];
            $title = $qa[2];
            $count = count($questions);

            $isDisabled = !$this->isMicrodataSchema() && $this->isDisabledSchema();
            if ($isSuperPage) {
                return $this->addStyles($isDisabled ? $content : $this->addFaqMicrodata($content));
            }
            $out = '<section' . ($isDisabled ? '' : ' itemscope itemtype="https://schema.org/FAQPage"') . '>';
            $out .= '<h2>' . $title . '</h2>';
            for ($i = 0; $i < $count; $i++) {
                if (isset($answers[$i]) && isset($questions[$i])) {
                    $out .= '<div' . ($isDisabled ? '' : ' itemscope itemprop="mainEntity" itemtype="https://schema.org/Question"') . '>'
                        . '<h3' . ($isDisabled ? '' : ' itemprop="name"') . '>' . $questions[$i] . '</h3>'
                        . '<div' . ($isDisabled ? '' : ' itemscope itemprop="acceptedAnswer" itemtype="https://schema.org/Answer"') . '>'
                        . '<div' . ($isDisabled ? '' : ' itemprop="text"') . '>' . $answers[$i] . '</div>'
                        . '</div>'
                        . '</div>';
                }
            }
            $out .= '</section>';

            // $out goes in through a callback: as a replacement string "$20" in an answer would mean "matched group 20"
            $result = preg_replace_callback('#<section class="schema-section">(.*?)</section>#s', function () use ($out) {
                return $out;
            }, $content);

            return $this->addStyles(is_string($result) ? $result : $content);
        }

        private function deleteImages($post_id)
        {
            $images = get_children([
                'post_parent' => $post_id,
                'post_type' => 'attachment',
                'post_mime_type' => 'image',
                'numberposts' => -1,
            ]);

            if (is_array($images)) {
                foreach ($images as $attachment) {
                    if (!is_object($attachment) || get_class($attachment) !== 'WP_Post') {
                        continue;
                    }
                    wp_delete_attachment($attachment->ID, true);
                }
            }
        }

        /**
         * Field images_meta of a publish request (SEO WRITING option "Image title, caption and description"): picture address =>
         * title (the heading of its section), caption, description. [] when the request has none (an article without the
         * option, an older SEO WRITING)
         *
         * @param array<string, mixed> $data
         * @return array<string, array<string, string>>
         */
        private function imagesMeta($data)
        {
            $meta = [];
            if (!isset($data['images_meta']) || !is_array($data['images_meta'])) {
                return $meta;
            }
            foreach ($data['images_meta'] as $row) {
                if (!is_array($row) || !isset($row['src']) || !is_scalar($row['src'])) {
                    continue;
                }
                $meta[(string)$row['src']] = [
                    'title' => (isset($row['title']) && is_scalar($row['title'])) ? sanitize_text_field((string)$row['title']) : '',
                    'caption' => (isset($row['caption']) && is_scalar($row['caption'])) ? sanitize_text_field((string)$row['caption']) : '',
                    'description' => (isset($row['description']) && is_scalar($row['description'])) ? sanitize_textarea_field((string)$row['description']) : '',
                ];
            }
            return $meta;
        }

        /**
         * The fields of one picture: the src of its tag is matched as it is and decoded
         *
         * @param array<string, array<string, string>> $images_meta of imagesMeta()
         * @param string $src
         * @return array<string, string> empty when the picture has none
         */
        private function imageMeta($images_meta, $src)
        {
            if (isset($images_meta[$src])) {
                return $images_meta[$src];
            }
            $decoded = html_entity_decode($src, ENT_QUOTES, self::MB_ENCODING);
            return isset($images_meta[$decoded]) ? $images_meta[$decoded] : [];
        }

        /**
         * Name of the picture's file (APIClient::loadImage() makes it safe): its title in lower case without accents
         * ("O Que Muda nos Nutrientes das Nozes" -> o-que-muda-nos-nutrientes-das-nozes.jpg), else its alt as before
         *
         * @param array<string, string> $meta of imageMeta()
         * @param string $alt
         * @return string
         */
        private function imageFileName($meta, $alt)
        {
            if (empty($meta['title'])) {
                return $alt;
            }
            $name = remove_accents($meta['title']);
            return function_exists('mb_strtolower') ? mb_strtolower($name, self::MB_ENCODING) : strtolower($name);
        }

        /**
         * Title, caption and description of the picture in the Media Library (the alt is set by the caller)
         *
         * @param int $attachment_id
         * @param array<string, string> $meta of imageMeta()
         */
        private function setImageFields($attachment_id, $meta)
        {
            $post = ['ID' => $attachment_id];
            if (!empty($meta['title'])) {
                $post['post_title'] = $meta['title'];
            }
            if (!empty($meta['caption'])) {
                $post['post_excerpt'] = $meta['caption'];
            }
            if (!empty($meta['description'])) {
                $post['post_content'] = $meta['description'];
            }
            if (count($post) > 1) {
                wp_update_post(wp_slash($post));
            }
        }

        /**
         * The picture of the Media Library in place of its <img> of the request. A picture with a caption (SEO WRITING option
         * "Image title, caption and description": <figure class="sw-image"><img><figcaption>) on a site with a classic theme
         * becomes a picture with a caption the way WordPress itself inserts one: [caption id="attachment_N" align="aligncenter"
         * width="W"]<img> caption[/caption]. The classic editor and the Classic block show it as one picture with its caption
         * (a bare <figure> looked like a quote there, client 844058, 19.11.2026) and the theme styles it as its own captions.
         * A block theme does not limit the width of [caption] to the text (Twenty Twenty-Five: 1024 px on a 760 px column), and
         * the split to Elementor drops shortcodes, so there the <figure> stays
         *
         * @param string $html
         * @param string $img the <img> tag of the request
         * @param int $attachment_id
         * @param string $alt
         * @param array<string, string> $meta of imageMeta()
         * @return string
         */
        private function placeImage($html, $img, $attachment_id, $alt, $meta)
        {
            $tag = get_image_tag($attachment_id, $alt, $alt, 'center', 'large');
            $caption = isset($meta['caption']) ? trim($meta['caption']) : '';
            if (($caption !== '') && $this->classicCaptions()
                && preg_match('#<figure class="sw-image"[^>]*>\s*' . preg_quote($img, '#') . '\s*<figcaption[^>]*>.*?</figcaption>\s*</figure>#su', $html, $figure)
            ) {
                $text = str_replace(['[', ']'], ['&#91;', '&#93;'], esc_html($caption));
                $captioned = image_add_caption($tag, $attachment_id, $text, $alt, 'center', '', 'large', $alt);
                if ($captioned !== $tag) {
                    return str_replace($figure[0], $captioned, $html);
                }
            }
            return str_replace($img, $tag, $html);
        }

        /**
         * Captions of SEO WRITING pictures go into the post as [caption] (placeImage()): a classic theme, no split to Elementor
         *
         * @return bool
         */
        private function classicCaptions()
        {
            if (function_exists('wp_is_block_theme') && wp_is_block_theme()) {
                return false;
            }
            return get_option('seowriting_split_to_elementor') !== 'yes';
        }

        private function downloadImages(&$data, $post_id, $featured_image, $is_update = false)
        {
            $html = $data['html'];

            if ($is_update === true) {
                $this->deleteImages($post_id);
            }

            if (preg_match_all('/<img .*src="([^">]+)"[^>]*>/uU', $html, $matches)) {
                $data['images'] = [];
                include_once(ABSPATH . 'wp-admin/includes/image.php');
                include_once(ABSPATH . 'wp-admin/includes/file.php');
                include_once(ABSPATH . 'wp-admin/includes/media.php');
                $api = $this->getAPIClient();
                $images = [];
                $images_meta = $this->imagesMeta($data);
                $webp = !empty($data['webp']);
                if ($webp) {
                    add_filter('wp_editor_set_quality', [$this, 'webpQuality'], 10, 2);
                }
                foreach ($matches[1] as $i => $path) {
                    $alt = '';
                    if (preg_match('/ alt="([^"]*)"/u', $matches[0][$i], $_matches)) {
                        $alt = html_entity_decode($_matches[1], ENT_COMPAT | ENT_HTML401, self::MB_ENCODING);
                    }
                    $meta = $this->imageMeta($images_meta, $path);

                    $attachment_id = 0;
                    if (isset($images[$path])) {
                        $attachment_id = $images[$path];
                    } elseif ($file = $api->loadImage($path, $this->imageFileName($meta, $alt))) {
                        if ($webp) {
                            $file = $this->toWebp($file);
                        }
                        $id = media_handle_sideload($file, $post_id);
                        $api->deleteImage($file);

                        if (is_wp_error($id)) {
                            $this->writeLog([
                                'type' => 'downloadImagesWpError',
                                'data' => $id->get_error_messages(),
                            ]);
                        } else {
                            $attachment_id = $id;
                            $images[$path] = $id;

                            if (strlen($alt) > 0) {
                                update_post_meta($attachment_id, '_wp_attachment_image_alt', $alt);
                            }
                            $this->setImageFields($attachment_id, $meta);
                        }
                    } else {
                        $this->writeLog([
                            'type' => 'downloadImagesApiError',
                            'path' => $path,
                            'data' => $api->error,
                        ]);
                    }

                    if ($attachment_id > 0) {
                        if ($featured_image) {
                            set_post_thumbnail($post_id, $attachment_id);
                            $featured_image = false;

                            $html = $this->removeFeaturedImage($html, $matches[0][$i]);
                        } else {
                            $data['images'][wp_get_attachment_url($attachment_id)] = $attachment_id;
                            $html = $this->placeImage($html, $matches[0][$i], $attachment_id, $alt, $meta);
                        }
                    }
                }

                if ($webp) {
                    remove_filter('wp_editor_set_quality', [$this, 'webpQuality'], 10);
                }

                if (count($images) > 0) {
                    wp_update_post([
                        'ID' => $post_id,
                        'post_content' => wp_slash($html)
                    ]);
                }

                $data['html'] = $html;
            }
        }

        /**
         * Why this site can't make WebP pictures: 'old_wordpress' (WordPress < 5.8 does not allow WebP uploads), 'no_editor'
         * (GD / Imagick of the server without WebP); '' when it can
         * @return string
         */
        private function webpUnsupportedReason()
        {
            if (!in_array('image/webp', get_allowed_mime_types(), true)) {
                return 'old_wordpress';
            }
            if (!function_exists('wp_image_editor_supports') || !wp_image_editor_supports(['mime_type' => 'image/webp'])) {
                return 'no_editor';
            }
            return '';
        }

        /**
         * The downloaded picture ($file of APIClient::loadImage()) as WebP. The same $file when the site can't make WebP, on an
         * error, for a GIF (may be animated) and when the WebP is not smaller; the original temporary file is deleted on success
         * @param array{name: string, type: string, tmp_name: string, error: int, size: int} $file
         * @return array{name: string, type: string, tmp_name: string, error: int, size: int}
         */
        private function toWebp($file)
        {
            if (in_array($file['type'], ['image/webp', 'image/gif'], true)) {
                return $file;
            }
            $reason = $this->webpUnsupportedReason();
            if ($reason !== '') {
                $this->writeLog([
                    'type' => 'webpUnsupported',
                    'data' => $reason,
                ]);
                return $file;
            }

            $editor = wp_get_image_editor($file['tmp_name'], [
                'mime_type' => $file['type'],
                'output_mime_type' => 'image/webp',
            ]);
            if (is_wp_error($editor)) {
                $this->writeLog([
                    'type' => 'webpEditorError',
                    'data' => $editor->get_error_messages(),
                ]);
                return $file;
            }
            $editor->set_quality(self::WEBP_QUALITY);
            $saved = $editor->save($file['tmp_name'] . '.webp', 'image/webp');
            if (is_wp_error($saved) || empty($saved['path']) || !file_exists($saved['path'])) {
                $this->writeLog([
                    'type' => 'webpSaveError',
                    'data' => is_wp_error($saved) ? $saved->get_error_messages() : '',
                ]);
                return $file;
            }

            $size = (int)@filesize($saved['path']);
            if (($size <= 0) || ($size >= $file['size'])) {
                @wp_delete_file($saved['path']);
                return $file;
            }

            @wp_delete_file($file['tmp_name']);
            $name = preg_replace('/\.[a-z0-9]+$/i', '', $file['name']);
            return [
                'name' => sanitize_file_name((is_string($name) && ($name !== '') ? $name : 'image') . '.webp'),
                'type' => 'image/webp',
                'tmp_name' => $saved['path'],
                'error' => UPLOAD_ERR_OK,
                'size' => $size,
            ];
        }

        /**
         * wp_editor_set_quality while our pictures are added as WebP: the sizes WordPress cuts from them get WEBP_QUALITY
         * (WordPress gives WebP 86 by default)
         * @param int $quality
         * @param string $mime_type
         * @return int
         */
        public function webpQuality($quality, $mime_type)
        {
            return ($mime_type === 'image/webp') ? self::WEBP_QUALITY : $quality;
        }

        /**
         * Removes the image that became the featured image, together with the wrapper
         * (and the caption) that would stay empty without it
         * @param string $html
         * @param string $img the <img> tag as it is written in $html
         * @return string
         */
        private function removeFeaturedImage($html, $img)
        {
            $tag = preg_quote($img, '#');
            $result = preg_replace(
                [
                    '#<div class="img-container">\s*' . $tag . '\s*(?:<p class="img-caption">(?:(?!</?(?:p|div|section)\b).)*</p>\s*)?</div>#s',
                    '#<p>\s*' . $tag . '\s*</p>#s',
                ],
                '',
                $html
            );

            return str_replace($img, '', is_string($result) ? $result : $html);
        }

        /**
         * Item 5 of PATCH.md: the time zone of the post date. Both dates are sent (post_date in the time of the site,
         * post_date_gmt in UTC), a draft stays without a GMT date, edit_date lets an update set the dates,
         * and a post that is already public is not hidden by a time ahead
         */
        private function publishPost($user_id, $data)
        {
            global $current_user;

            $maxExecutionTime = (int)ini_get('max_execution_time');
            @set_time_limit(120);

            $post_status = (isset($data['publish']) && intval($data['publish']) === 1) ? 'publish' : 'draft';
            $post_time = time();

            if (($post_status === 'publish') && isset($data['post_time'])) {
                $new_post_time = intval($data['post_time']);
                if ($new_post_time > 0) {
                    if ($new_post_time > $post_time) {
                        $post_status = 'future';
                    }
                    $post_time = $new_post_time;
                }
            }
            $content = wp_kses(
                $this->clearSchemaSection(
                    str_replace('itemscope="" itemprop=', 'itemscope itemprop=', $data['html'])
                ),
                wp_kses_allowed_html('post')
            );
            $data['html'] = trim($content);
            if (isset($data['author_id'])) {
                $user_id = (int)$data['author_id'];
            }
            $current_user = new WP_User($user_id);
            $post_type = isset($data['post_type']) ? $data['post_type'] : 'post';
            // post_time is a Unix time. WordPress reads post_date as the local time of the site and post_date_gmt as UTC:
            // gmdate() in post_date with no post_date_gmt moved the post by the UTC offset of the site
            // (west of UTC "Publish" became a scheduled post, east of UTC a scheduled post went out early)
            $post_date_gmt = gmdate('Y-m-d H:i:s', $post_time);
            $new_post = [
                'post_title' => sanitize_text_field($data['theme']),
                'post_content' => $content,
                'post_status' => $post_status,
                'post_date' => get_date_from_gmt($post_date_gmt),
                // a draft keeps the WordPress mark "no date yet": it gets its date when it is published
                'post_date_gmt' => ($post_status === 'draft') ? '0000-00-00 00:00:00' : $post_date_gmt,
                // without edit_date wp_update_post() drops both dates when the post to update is still a draft
                'edit_date' => ($post_status !== 'draft'),
                'post_author' => $user_id,
                'post_type' => $post_type,
                'post_excerpt' => isset($data['excerpt']) && (int)$data['excerpt'] === 1
                    ? (isset($data['description']) ? sanitize_text_field($data['description']) : '')
                    : '',
            ];

            if (in_array('category', get_object_taxonomies($post_type))) {
                $new_post['post_category'] = array_map('intval', explode(',', isset($data['category']) ? sanitize_text_field($data['category']) : '0'));
            } else {
                $ids = array_map('intval', explode(',', isset($data['category']) ? sanitize_text_field($data['category']) : '0'));
                foreach ($ids as $id) {
                    $term = get_term($id);
                    if ($term instanceof \WP_Term) {
                        $taxonomy_name = $term->taxonomy;
                        if (!isset($new_post['tax_input'])) {
                            $new_post['tax_input'] = [];
                        }
                        if (!isset($new_post['tax_input'][$taxonomy_name])) {
                            $new_post['tax_input'][$taxonomy_name] = [];
                        }
                        $new_post['tax_input'][$taxonomy_name][] = $id;
                    }
                }
            }

            if (isset($data['post_slug'])) {
                $slug = sanitize_title($data['post_slug']);
                if (strlen($slug) > 0) {
                    $new_post['post_name'] = $slug;
                }
            }

            if (isset($data['post_type']) && $data['post_type'] === 'page' && isset($data['parent_id'])) {
                global $wpdb;
                $new_post['post_parent'] = $data['parent_id'];
                if (isset($data['sort_order'])) {
                    $new_post['menu_order'] = $data['sort_order'];
                } else {
                    $sort_order = $wpdb->get_var($wpdb->prepare("select max(menu_order)+1 from $wpdb->posts where post_parent = %s", $data['parent_id']));
                    if ($sort_order) {
                        $new_post['menu_order'] = $sort_order;
                    }
                }
            }

            $is_update = is_array($data) && isset($data['post_id']);
            if ($is_update) {
                $new_post['ID'] = intval($data['post_id']);
                // a post that is already public is not taken off the site: with a date ahead WordPress would make it
                // a scheduled post and hide it until then. Its content is updated, its status and both dates stay
                if (($post_status === 'future') && (get_post_status($new_post['ID']) === 'publish')) {
                    $new_post['post_status'] = 'publish';
                    unset($new_post['post_date'], $new_post['post_date_gmt'], $new_post['edit_date']);
                }
                $post_id = wp_update_post($new_post, true);
            } else {
                $post_id = wp_insert_post($new_post, true);
            }
            if (is_wp_error($post_id)) {
                return [
                    'result' => 0,
                    'error' => $post_id->get_error_message(),
                ];
            }

            if (!empty($data['tags']) && is_array($data['tags'])) {
                $rs = wp_set_post_tags($post_id, $data['tags']);
                if (is_wp_error($rs)) {
                    $this->writeLog([
                        'type' => 'setPostTags',
                        'id' => $post_id,
                        'data' => $rs->get_error_message(),
                        'tags' => $data['tags'],
                    ]);
                }
            }

            $this->downloadImages($data, $post_id, isset($data['featured_image']), $is_update);

            include_once(__DIR__ . '/classes/post-meta.php');
            $pm = new \SEOWriting\PostMeta($post_id);
            $pm->set($data);

            @set_time_limit($maxExecutionTime);

            add_post_meta($post_id, self::SETTINGS_GENERATOR_NAME_KEY, self::SETTINGS_GENERATOR_NAME, true);
            add_post_meta($post_id, self::SETTINGS_GENERATOR_PAGE_TYPE, isset($data['ct'])  ? seowriting_util_escape($data['ct']) : 'unk', true);

            return [
                'result' => 1,
                'post_id' => $post_id,
                'url' => wp_get_shortlink($post_id),
                'slug' => get_permalink($post_id)
            ];
        }

        /**
         * Update of an existing post from the SEO WRITING API (PUT /v1/site/{site_id}/posts/{post_id}), webhook action "update_post".
         * Only the given fields change: html (post content), post_title, seo_title / seo_description (active SEO plugins).
         * Status, dates, author, slug, categories, tags, excerpt, featured image and the images attached to the post stay as they are
         * (publishPost() resets them on an update and downloadImages() deletes the attached images). Images of the new HTML that are
         * not on this site are downloaded and attached, images already on the site are kept. Before the change the current state is
         * saved as a revision (when the site keeps revisions), so it can be restored in the WordPress editor.
         *
         * @param array<string, mixed> $data
         * @return array<string, mixed>
         */
        private function updatePost($data)
        {
            $post_id = (isset($data['post_id']) && is_numeric($data['post_id'])) ? intval($data['post_id']) : 0;
            $post = ($post_id > 0) ? get_post($post_id) : null;
            if (!($post instanceof WP_Post)
                || !in_array($post->post_type, $this->getPostTypes(), true)
                || in_array($post->post_status, ['trash', 'auto-draft', 'inherit'], true)
            ) {
                return [
                    'result' => 0,
                    'error' => 'post_not_found',
                ];
            }

            $update = ['ID' => $post_id];
            if (isset($data['html'])) {
                if (get_post_meta($post_id, '_elementor_edit_mode', true) === 'builder') {
                    // Elementor shows _elementor_data, not post_content: a new content would not appear on the page
                    return [
                        'result' => 0,
                        'error' => 'page_builder',
                    ];
                }

                // wp_kses() removes the <script> / <style> tags but keeps their text: they go with their content first
                $raw = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', is_scalar($data['html']) ? (string)$data['html'] : '');
                $html = wp_kses(
                    $this->clearSchemaSection(str_replace('itemscope="" itemprop=', 'itemscope itemprop=', is_string($raw) ? $raw : '')),
                    $this->updateAllowedHtml()
                );
                $html = trim($this->removeForeignIframes($html));
                if ($html === '') {
                    return [
                        'result' => 0,
                        'error' => 'empty_content',
                    ];
                }

                @set_time_limit(120);
                $update['post_content'] = $this->importImages($html, $post_id, !empty($data['webp']));
            }

            if (isset($data['post_title'])) {
                $title = sanitize_text_field(is_scalar($data['post_title']) ? (string)$data['post_title'] : '');
                if ($title === '') {
                    return [
                        'result' => 0,
                        'error' => 'empty_title',
                    ];
                }
                $update['post_title'] = $title;
            }

            $revisions = wp_revisions_enabled($post);
            $revision_id = 0;
            if (count($update) > 1) {
                if ($revisions) {
                    // the state before the change; skipped by WordPress when the latest revision already has it
                    $rev = wp_save_post_revision($post_id);
                    if (is_int($rev) && ($rev > 0)) {
                        $revision_id = $rev;
                    } else {
                        $last = wp_get_post_revisions($post_id, ['numberposts' => 1]);
                        if (is_array($last) && (count($last) > 0)) {
                            reset($last);
                            $revision_id = (int)key($last);
                        }
                    }
                }

                // wp_update_post() keeps every field that is not passed and expects slashed values
                $rs = wp_update_post(wp_slash($update), true);
                if (is_wp_error($rs)) {
                    return [
                        'result' => 0,
                        'error' => $rs->get_error_message(),
                    ];
                }
            }

            $seo = [];
            if (isset($data['seo_title']) || isset($data['seo_description'])) {
                include_once(__DIR__ . '/classes/post-meta.php');
                $pm = new \SEOWriting\PostMeta($post_id);
                $seo = $pm->setSeo(
                    (isset($data['seo_title']) && is_scalar($data['seo_title'])) ? (string)$data['seo_title'] : null,
                    (isset($data['seo_description']) && is_scalar($data['seo_description'])) ? (string)$data['seo_description'] : null
                );
            }

            return [
                'result' => 1,
                'post_id' => $post_id,
                'url' => get_permalink($post_id),
                'revision_id' => $revision_id,
                'revisions' => $revisions ? 1 : 0,
                'seo' => $seo,
            ];
        }

        /**
         * Tags of an updated post: the ones WordPress allows in posts, plus iframe (removeForeignIframes() keeps YouTube / Vimeo only),
         * so the video players of an existing post survive an update
         *
         * @return array<string, array<string, bool>>
         */
        private function updateAllowedHtml()
        {
            $allowed = wp_kses_allowed_html('post');
            $allowed['iframe'] = [
                'src' => true,
                'width' => true,
                'height' => true,
                'title' => true,
                'frameborder' => true,
                'allow' => true,
                'allowfullscreen' => true,
                'loading' => true,
                'referrerpolicy' => true,
                'style' => true,
                'class' => true,
            ];
            return $allowed;
        }

        /**
         * @param string $html
         * @return string
         */
        private function removeForeignIframes($html)
        {
            $result = preg_replace_callback('#<iframe\b[^>]*>.*?</iframe>|<iframe\b[^>]*>#is', function ($matches) {
                if (preg_match('#\ssrc=["\']https://(www\.)?(youtube\.com|youtube-nocookie\.com|player\.vimeo\.com)/#i', $matches[0])) {
                    return $matches[0];
                }
                return '';
            }, $html);
            return is_string($result) ? $result : $html;
        }

        /**
         * Images of an updated post: one that is not on this site is downloaded into the media library, attached to the post and put
         * in place of the original tag (as downloadImages()); one already on the site (relative url, the site or uploads host) stays as
         * it is. A failed download keeps the original tag. At most 10 downloads per update, the rest stay as they are.
         *
         * @param string $html
         * @param int $post_id
         * @param bool $webp the pictures go into the media library as WebP when the site can make WebP (toWebp())
         * @return string
         */
        private function importImages($html, $post_id, $webp = false)
        {
            if (!preg_match_all('/<img .*src="([^">]+)"[^>]*>/uU', $html, $matches)) {
                return $html;
            }

            include_once(ABSPATH . 'wp-admin/includes/image.php');
            include_once(ABSPATH . 'wp-admin/includes/file.php');
            include_once(ABSPATH . 'wp-admin/includes/media.php');
            $api = $this->getAPIClient();
            $max_downloads = 10;
            $downloads = 0;
            $tags = [];

            foreach ($matches[1] as $i => $src) {
                $url = html_entity_decode($src, ENT_QUOTES, self::MB_ENCODING);
                if ($this->isLocalImage($url)) {
                    continue;
                }

                if (!isset($tags[$url])) {
                    if ($downloads >= $max_downloads) {
                        continue;
                    }
                    $downloads++;
                    $tags[$url] = '';

                    $alt = '';
                    if (preg_match('/ alt="([^"]*)"/u', $matches[0][$i], $_matches)) {
                        $alt = html_entity_decode($_matches[1], ENT_COMPAT | ENT_HTML401, self::MB_ENCODING);
                    }

                    $file = $api->loadImage($url, $alt);
                    if ($file) {
                        if ($webp) {
                            $file = $this->toWebp($file);
                            add_filter('wp_editor_set_quality', [$this, 'webpQuality'], 10, 2);
                        }
                        $id = media_handle_sideload($file, $post_id);
                        if ($webp) {
                            remove_filter('wp_editor_set_quality', [$this, 'webpQuality'], 10);
                        }
                        $api->deleteImage($file);

                        if (is_wp_error($id)) {
                            $this->writeLog([
                                'type' => 'updatePostImageWpError',
                                'data' => $id->get_error_messages(),
                            ]);
                        } else {
                            if (strlen($alt) > 0) {
                                update_post_meta($id, '_wp_attachment_image_alt', $alt);
                            }
                            $tags[$url] = get_image_tag($id, $alt, $alt, 'center', 'large');
                        }
                    } else {
                        $this->writeLog([
                            'type' => 'updatePostImageApiError',
                            'path' => $url,
                            'data' => $api->error,
                        ]);
                    }
                }

                if ($tags[$url] !== '') {
                    $html = str_replace($matches[0][$i], $tags[$url], $html);
                }
            }

            return $html;
        }

        /**
         * True for an image that is already on this site: a relative url, or the host of the site, its home or its uploads
         * (also a CDN set as the uploads url); "www." is ignored. Urls without a host (data:...) are kept as they are too.
         *
         * @param string $url
         * @return bool
         */
        private function isLocalImage($url)
        {
            if ((strpos($url, '//') !== 0) && !preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
                return true;
            }

            $host = parse_url((strpos($url, '//') === 0) ? 'https:' . $url : $url, PHP_URL_HOST);
            if (!is_string($host) || ($host === '')) {
                return true;
            }
            $host = preg_replace('/^www\./', '', strtolower($host));

            $own = [home_url(), site_url()];
            $uploads = wp_upload_dir(null, false);
            if (is_array($uploads) && !empty($uploads['baseurl'])) {
                $own[] = $uploads['baseurl'];
            }
            foreach ($own as $own_url) {
                $own_host = parse_url((string)$own_url, PHP_URL_HOST);
                if (is_string($own_host) && (preg_replace('/^www\./', '', strtolower($own_host)) === $host)) {
                    return true;
                }
            }
            return false;
        }

        public function onSearchPages($where, $wp_query)
        {
            global $wpdb;
            if ($search_term = $wp_query->get('post_title_like')) {
                /** @phpstan-ignore-next-line */
                $where .= ' AND ' . $wpdb->posts . '.post_title LIKE \'%' . esc_sql($wpdb->esc_like($search_term)) . '%\'';
            }

            return $where;
        }

        /**
         * @param string $css
         * @return string
         */
        public function setCSS($css)
        {
            $css = trim($css);
            if (strlen($css) === 0) {
                return "empty css";
            }

            delete_option(self::SETTINGS_CSS_KEY);
            if (intval(update_option(self::SETTINGS_CSS_KEY, $css)) === 1) {
                // a folder that cannot be written: pageCSS() takes the copy in the options
                @file_put_contents($this->css_file, $css);
            } else {
                return "cannot update css option";
            }
            delete_option(self::SETTINGS_CSS_HASH_KEY);
            if (!update_option(self::SETTINGS_CSS_HASH_KEY, md5($css))) {
                return "cannot update css hash option";
            }

            return "";
        }

        /**
         * @param string $query
         * @param int $limit
         */
        public function searchPages($query, $limit = 10)
        {
            if ($limit < 10) {
                $limit = 10;
            }

            add_filter('posts_where', [$this, 'onSearchPages'], 10, 2);
            $pages = new WP_Query([
                'post_type' => 'page',
                'post_title_like' => $query,
                'posts_per_page' => $limit,
                'post_status' => 'publish',
            ]);
            remove_filter('posts_where', [$this, 'onSearchPages']);

            $res = [];
            if ($pages->have_posts()) {
                while ($pages->have_posts()) {
                    $pages->the_post();
                    $res[] = [
                        'id' => get_the_ID(),
                        'title' => get_the_title(),
                    ];
                }
                wp_reset_postdata();
            }

            return $res;
        }


        public function getVersion()
        {
            return $this->version;
        }

        public function getPost($post_id)
        {
            $post = get_post($post_id);
            if (!$post || !($post instanceof WP_Post) || $post->post_status !== 'publish') {
                return false;
            }
            return [
                'id' => (int)$post->ID,
                'content' => $post->post_content,
                'title' => $post->post_title,
                'url' => get_permalink($post->ID)
            ];
        }

        public function getPosts($page = 1, $per_page = 50)
        {
            $result = [];

            $query = new WP_Query([
                'post_type' => ['page', 'post'],
                'post_status' => 'publish',
                'posts_per_page' => $per_page,
                'paged' => $page,
                'order' => 'DESC',
                'orderby' => 'ID'
            ]);
            if ($query->have_posts()) {
                while ($query->have_posts()) {
                    $query->the_post();
                    $result[] = [
                        'id' => intval(get_the_ID()),
                        'content' => get_the_content(),
                        'title' => get_the_title(),
                        'url' => get_permalink()
                    ];
                }
            }
            wp_reset_postdata();

            return $result;
        }

        /**
         * A scalar request field as a trimmed string ('' when it is absent or not a scalar)
         * @param array<mixed> $data
         * @param string $key
         * @return string
         */
        private function changesParam($data, $key)
        {
            return (isset($data[$key]) && is_scalar($data[$key])) ? trim((string)$data[$key]) : '';
        }

        /**
         * Read-only list of the posts of the site for SEO WRITING, by ID ascending ("after_id" continues):
         * everything published (an empty "since"), what changed since a moment ("since", GMT) or given posts ("ids").
         * Nothing is written to the site and the_content filters are not run: "content" is post_content as stored.
         * Published posts come in full ("fields" = full) or as a short record ("fields" = list); a post with a password
         * comes without the content. Drafts, pending, private, scheduled and trashed posts come only with "since" or
         * "ids", always as a short record: no title, url or content.
         * A full record without a password also has the data of the post as a visitor sees it: "excerpt", "image",
         * "terms" and, for a WooCommerce product, "product" (postProduct()). "types" = all reads every public
         * content type of the site (changesAllTypes()); the answer names the types that were read ("types") and the
         * labels of the taxonomies met in the portion ("taxonomies").
         * @param array<mixed> $data
         * @return array<string, mixed>
         */
        private function getChanges($data)
        {
            global $wpdb;

            $fields = $this->changesParam($data, 'fields');
            if ($fields === '') {
                $fields = 'full';
            }
            if (($fields !== 'full') && ($fields !== 'list')) {
                return ['result' => 0, 'error' => 'bad_fields'];
            }
            $full = ($fields === 'full');

            $since = $this->changesParam($data, 'since');
            if (($since !== '') && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $since)) {
                return ['result' => 0, 'error' => 'bad_since'];
            }

            $ids = [];
            $idsParam = $this->changesParam($data, 'ids');
            if ($idsParam !== '') {
                foreach (explode(',', $idsParam) as $v) {
                    $v = trim($v);
                    if ($v === '') {
                        continue;
                    }
                    if (!preg_match('/^[1-9]\d{0,17}$/', $v)) {
                        return ['result' => 0, 'error' => 'bad_ids'];
                    }
                    $ids[(int)$v] = (int)$v;
                }
                if ((count($ids) === 0) || (count($ids) > 50)) {
                    return ['result' => 0, 'error' => 'bad_ids'];
                }
            }

            $afterId = max(0, (int)$this->changesParam($data, 'after_id'));
            $limit = (int)$this->changesParam($data, 'limit');
            if ($limit < 1) {
                $limit = (count($ids) > 0) ? count($ids) : ($full ? 20 : 500);
            }
            $limit = min($limit, $full ? 50 : 2000);
            $maxBytes = (int)$this->changesParam($data, 'max_bytes');
            if ($maxBytes < 1) {
                $maxBytes = 2000000;
            }
            $maxBytes = max(100000, min($maxBytes, 5000000));

            $now = gmdate('Y-m-d H:i:s');
            $ret = [
                'result' => 1,
                'posts' => [],
                'total' => 0,
                'has_more' => 0,
                'last_id' => $afterId,
                'now_gmt' => $now,
                'locale' => get_locale(),
                'types' => [],
            ];
            if ($full) {
                // an object in JSON also when it is empty
                $ret['taxonomies'] = new \stdClass();
            }

            $types = [];
            $typesParam = $this->changesParam($data, 'types');
            if ($typesParam === 'all') {
                foreach ($this->changesAllTypes() as $v) {
                    $types[$v] = $v;
                }
            } else {
                $allowedTypes = $this->getPostTypes();
                foreach (explode(',', ($typesParam === '') ? 'post,page' : $typesParam) as $v) {
                    $v = trim($v);
                    if (($v !== '') && in_array($v, $allowedTypes, true)) {
                        $types[$v] = $v;
                    }
                }
            }
            $ret['types'] = array_values($types);
            if (count($types) === 0) {
                return $ret;
            }

            // a post that is not public is reported only as "it is not public any more": with a date or by its ID
            $statuses = ['publish'];
            if (($since !== '') || (count($ids) > 0)) {
                $statuses = ['publish', 'future', 'draft', 'pending', 'private', 'trash'];
            }

            $withVariations = isset($types['product']);
            $where = 'post_type IN (' . implode(',', array_fill(0, count($types), '%s')) . ')'
                . ' AND post_status IN (' . implode(',', array_fill(0, count($statuses), '%s')) . ')';
            $args = array_merge(array_values($types), $statuses);
            if (count($ids) > 0) {
                $where .= ' AND ID IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')';
                $args = array_merge($args, array_values($ids));
            } elseif ($since !== '') {
                // a scheduled post is published without a new post_modified_gmt: its post_date_gmt is the change
                $changed = 'IF(post_date_gmt > post_modified_gmt, post_date_gmt, post_modified_gmt) >= %s';
                if ($withVariations) {
                    // WooCommerce saves the price of a variation in the variation: its product keeps the old date
                    $where .= " AND ({$changed} OR (post_type = 'product' AND ID IN (SELECT v.post_parent FROM {$wpdb->posts} v"
                        . " WHERE v.post_type = 'product_variation' AND v.post_modified_gmt >= %s)))";
                    $args[] = $since;
                    $args[] = $since;
                } else {
                    $where .= " AND {$changed}";
                    $args[] = $since;
                }
            }

            $countSql = $wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE {$where}", $args);
            $listSql = $wpdb->prepare(
                "SELECT ID, post_type, post_status, (post_password <> '') AS has_password, post_date_gmt, post_modified_gmt"
                . ($withVariations ? ", IF(post_type = 'product', (SELECT MAX(v.post_modified_gmt) FROM {$wpdb->posts} v"
                    . " WHERE v.post_parent = {$wpdb->posts}.ID AND v.post_type = 'product_variation'), NULL) AS variation_modified_gmt" : '')
                . " FROM {$wpdb->posts} WHERE {$where} AND ID > %d ORDER BY ID ASC LIMIT %d",
                array_merge($args, [$afterId, $limit + 1])
            );
            if (!is_string($countSql) || !is_string($listSql)) {
                return ['result' => 0, 'error' => 'query_failed'];
            }
            $total = $wpdb->get_var($countSql);
            $ret['total'] = is_numeric($total) ? (int)$total : 0;
            $rows = $wpdb->get_results($listSql, ARRAY_A);
            if (!is_array($rows)) {
                return ['result' => 0, 'error' => 'query_failed'];
            }

            $hasMore = (count($rows) > $limit);
            if ($hasMore) {
                $rows = array_slice($rows, 0, $limit);
            }

            if ($full) {
                // one query for the editor marks of the whole portion
                $publicIds = [];
                foreach ($rows as $row) {
                    if (is_array($row) && ($this->changesParam($row, 'post_status') === 'publish')) {
                        $publicIds[] = (int)$this->changesParam($row, 'ID');
                    }
                }
                if (count($publicIds) > 0) {
                    update_postmeta_cache($publicIds);
                    // and one query for the terms of the portion
                    update_object_term_cache($publicIds, array_values($types));
                }
            }

            $posts = [];
            $taxonomyLabels = [];
            $lastId = $afterId;
            $used = 0;
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id = (int)$this->changesParam($row, 'ID');
                if ($id < 1) {
                    continue;
                }
                $status = $this->changesParam($row, 'post_status');
                $hasPassword = ($this->changesParam($row, 'has_password') === '1');
                $dateGmt = $this->changesParam($row, 'post_date_gmt');
                $modifiedGmt = $this->changesParam($row, 'post_modified_gmt');
                $changedGmt = (strcmp($dateGmt, $modifiedGmt) > 0) ? $dateGmt : $modifiedGmt;
                $variationGmt = $this->changesParam($row, 'variation_modified_gmt');
                if (strcmp($variationGmt, $changedGmt) > 0) {
                    $changedGmt = $variationGmt;
                }
                $item = [
                    'id' => $id,
                    'type' => $this->changesParam($row, 'post_type'),
                    'status' => $status,
                    'visibility' => ($status === 'private') ? 'private' : ($hasPassword ? 'password' : 'public'),
                    'modified_gmt' => $modifiedGmt,
                    'changed_gmt' => $changedGmt,
                ];

                if ($full && ($status === 'publish')) {
                    $p = get_post($id);
                    if (!($p instanceof WP_Post)) {
                        // deleted between the two queries
                        $lastId = $id;
                        continue;
                    }
                    $bytes = strlen($p->post_content);
                    $withContent = (!$hasPassword && ($bytes <= $maxBytes));
                    if ($withContent && ($used > 0) && (($used + $bytes) > $maxBytes)) {
                        // the portion is full: this post starts the next one
                        $hasMore = true;
                        break;
                    }
                    $url = get_permalink($p);
                    $item['url'] = is_string($url) ? $url : '';
                    $item['title'] = $p->post_title;
                    $item['date_gmt'] = $dateGmt;
                    $item['editor'] = $this->postEditor($p);
                    $item['content_bytes'] = $bytes;
                    if (!$hasPassword) {
                        $item['excerpt'] = $p->post_excerpt;
                        $item['image'] = $this->postImage($p);
                        $item['terms'] = $this->postTerms($p, $taxonomyLabels);
                        $product = $this->postProduct($p);
                        if ($product !== null) {
                            $item['product'] = $product;
                        }
                    }
                    if ($withContent) {
                        $item['content'] = $p->post_content;
                        $used += $bytes;
                    } else {
                        $item['skipped'] = $hasPassword ? 'password' : 'too_large';
                    }
                }

                $posts[] = $item;
                $lastId = $id;
            }

            $ret['posts'] = $posts;
            $ret['has_more'] = $hasMore ? 1 : 0;
            $ret['last_id'] = $lastId;
            if ($full && (count($taxonomyLabels) > 0)) {
                ksort($taxonomyLabels);
                $ret['taxonomies'] = $taxonomyLabels;
            }

            return $ret;
        }

        /**
         * "types" = all of getChanges(): posts, pages and the custom content types of the site, those that are public,
         * have their own pages and are in the site search. Without attachments and the service types of page builders.
         * @return array<int, string>
         */
        private function changesAllTypes()
        {
            $types = ['post', 'page'];
            foreach (get_post_types(['public' => true, '_builtin' => false], 'objects') as $type) {
                if (!($type instanceof WP_Post_Type)) {
                    continue;
                }
                if (in_array($type->name, ['attachment', 'elementor_library', 'e-floating-buttons'], true)) {
                    continue;
                }
                if (empty($type->publicly_queryable) || !empty($type->exclude_from_search)) {
                    continue;
                }
                $types[] = $type->name;
            }
            return $types;
        }

        /**
         * The url of the featured image (of a product: its image), '' when there is none
         * @param WP_Post $post
         * @return string
         */
        private function postImage($post)
        {
            $imageId = get_post_thumbnail_id($post->ID);
            if (!is_numeric($imageId) || ((int)$imageId < 1)) {
                return '';
            }
            $url = wp_get_attachment_url((int)$imageId);
            return is_string($url) ? $url : '';
        }

        /**
         * The terms of the post in its public taxonomies, by names: taxonomies by their name, terms by their name, so
         * that the same post gives the same record. Without post formats and the attribute taxonomies of WooCommerce
         * (pa_...: they are in the product attributes).
         * @param WP_Post $post
         * @param array<string, string> $labels taxonomy name => label, filled for the taxonomies met
         * @return array<int, array<string, mixed>>
         */
        private function postTerms($post, &$labels)
        {
            $taxonomies = get_object_taxonomies($post->post_type, 'objects');
            ksort($taxonomies);
            $out = [];
            foreach ($taxonomies as $taxonomy) {
                if (!($taxonomy instanceof WP_Taxonomy)) {
                    continue;
                }
                $name = (string)$taxonomy->name;
                if (empty($taxonomy->public) || ($name === 'post_format') || (strpos($name, 'pa_') === 0)) {
                    continue;
                }
                $terms = get_the_terms($post->ID, $name);
                if (!is_array($terms)) {
                    continue;
                }
                $names = [];
                foreach ($terms as $term) {
                    if ($term instanceof WP_Term) {
                        $names[] = (string)$term->name;
                    }
                }
                if (count($names) === 0) {
                    continue;
                }
                sort($names, SORT_STRING);
                $out[] = ['taxonomy' => $name, 'names' => $names];
                $labels[$name] = (string)$taxonomy->label;
            }
            return $out;
        }

        /**
         * A WooCommerce function ('wc_get_product') or method ([$product, 'get_price']); null when it does not exist.
         * WooCommerce may be absent: nothing of it is called in the code directly.
         * @param mixed $callable
         * @param mixed ...$args
         * @return mixed
         */
        private function wcCall($callable, ...$args)
        {
            return is_callable($callable) ? call_user_func_array($callable, $args) : null;
        }

        /**
         * A method of a WooCommerce object as a string ('' when there is no such method or the value is not a scalar)
         * @param mixed $object
         * @param string $method
         * @param mixed ...$args
         * @return string
         */
        private function wcValue($object, $method, ...$args)
        {
            if (!is_object($object)) {
                return '';
            }
            $value = $this->wcCall([$object, $method], ...$args);
            if (is_bool($value)) {
                return $value ? '1' : '';
            }
            return is_scalar($value) ? (string)$value : '';
        }

        /**
         * A price as the shop shows it to a visitor (with or without the tax, as the shop is set), a string with the
         * decimals of the shop; '' for an empty price
         * @param mixed $product
         * @param string $price
         * @param bool $shown true when $price is already the shown one (prices of the variations)
         * @return string
         */
        private function wcPrice($product, $price, $shown = false)
        {
            if ($price === '') {
                return '';
            }
            $value = $shown ? $price : $this->wcCall('wc_get_price_to_display', $product, ['price' => $price]);
            $decimals = $this->wcCall('wc_get_price_decimals');
            $text = $this->wcCall('wc_format_decimal', $value, is_numeric($decimals) ? (int)$decimals : 2);
            return is_scalar($text) ? (string)$text : '';
        }

        /**
         * The data of a WooCommerce product a visitor sees on its page: kind, prices, SKU, availability, weight,
         * dimensions, attributes. Never the stock quantity, sales, cost or any hidden field. null when the post is not
         * a product or WooCommerce is not active.
         * The prices of a product with variations are read through WooCommerce, which may refresh its own price cache
         * (a transient), as it does when a visitor opens the product.
         * @param WP_Post $post
         * @return array<string, mixed>|null
         */
        private function postProduct($post)
        {
            if (($post->post_type !== 'product') || !function_exists('wc_get_product') || !function_exists('wc_get_price_to_display')) {
                return null;
            }
            $product = $this->wcCall('wc_get_product', $post->ID);
            if (!is_object($product) || ($this->wcValue($product, 'get_type') === '')) {
                return null;
            }

            $kind = $this->wcValue($product, 'get_type');
            $currency = $this->wcCall('get_woocommerce_currency');
            $taxOn = $this->wcCall('wc_tax_enabled');
            $taxShown = get_option('woocommerce_tax_display_shop');
            $onSale = ($this->wcValue($product, 'is_on_sale') === '1');
            $out = [
                'kind' => $kind,
                'currency' => is_scalar($currency) ? (string)$currency : '',
                'tax' => ($taxOn && is_string($taxShown)) ? $taxShown : '',
                'price' => '',
                'regular_price' => '',
                'sale_price' => '',
                'on_sale' => $onSale ? 1 : 0,
            ];

            if ($kind === 'variable') {
                $out['price_min'] = $this->wcPrice($product, $this->wcValue($product, 'get_variation_price', 'min', true), true);
                $out['price_max'] = $this->wcPrice($product, $this->wcValue($product, 'get_variation_price', 'max', true), true);
                $out['regular_price_min'] = $this->wcPrice($product, $this->wcValue($product, 'get_variation_regular_price', 'min', true), true);
                $out['regular_price_max'] = $this->wcPrice($product, $this->wcValue($product, 'get_variation_regular_price', 'max', true), true);
                $out['price'] = $out['price_min'];
            } elseif ($kind === 'grouped') {
                $min = null;
                $max = null;
                $children = $this->wcCall([$product, 'get_children']);
                foreach (array_slice(is_array($children) ? $children : [], 0, 50) as $childId) {
                    $child = is_numeric($childId) ? $this->wcCall('wc_get_product', (int)$childId) : null;
                    if (!is_object($child) || ($this->wcValue($child, 'get_status') !== 'publish')) {
                        continue;
                    }
                    $price = $this->wcPrice($child, $this->wcValue($child, 'get_price'));
                    if ($price === '') {
                        continue;
                    }
                    if (($min === null) || ((float)$price < (float)$min)) {
                        $min = $price;
                    }
                    if (($max === null) || ((float)$price > (float)$max)) {
                        $max = $price;
                    }
                }
                $out['price_min'] = ($min === null) ? '' : $min;
                $out['price_max'] = ($max === null) ? '' : $max;
                $out['price'] = $out['price_min'];
            } else {
                $out['price'] = $this->wcPrice($product, $this->wcValue($product, 'get_price'));
                $out['regular_price'] = $this->wcPrice($product, $this->wcValue($product, 'get_regular_price'));
                $out['sale_price'] = $onSale ? $this->wcPrice($product, $this->wcValue($product, 'get_sale_price')) : '';
            }

            $out['sku'] = $this->wcValue($product, 'get_sku');
            $out['in_stock'] = ($this->wcValue($product, 'is_in_stock') === '1') ? 1 : 0;
            $out['stock_status'] = $this->wcValue($product, 'get_stock_status');
            $out['catalog_visibility'] = $this->wcValue($product, 'get_catalog_visibility');

            $weightUnit = get_option('woocommerce_weight_unit');
            $dimensionUnit = get_option('woocommerce_dimension_unit');
            $out['weight'] = $this->wcValue($product, 'get_weight');
            $out['weight_unit'] = is_string($weightUnit) ? $weightUnit : '';
            $out['dimensions'] = [
                'length' => $this->wcValue($product, 'get_length'),
                'width' => $this->wcValue($product, 'get_width'),
                'height' => $this->wcValue($product, 'get_height'),
            ];
            $out['dimension_unit'] = is_string($dimensionUnit) ? $dimensionUnit : '';

            if ($kind === 'external') {
                $out['external_url'] = $this->wcValue($product, 'get_product_url');
                $out['button_text'] = $this->wcValue($product, 'single_add_to_cart_text');
            }

            // only the attributes a visitor sees: shown on the product page or used to choose a variation
            $attributes = [];
            $list = $this->wcCall([$product, 'get_attributes']);
            foreach ((is_array($list) ? $list : []) as $attribute) {
                if (!is_object($attribute)) {
                    continue;
                }
                $visible = ($this->wcValue($attribute, 'get_visible') === '1');
                $forVariation = ($this->wcValue($attribute, 'get_variation') === '1');
                if (!$visible && !$forVariation) {
                    continue;
                }
                $name = $this->wcValue($attribute, 'get_name');
                if ($name === '') {
                    continue;
                }
                $label = $this->wcCall('wc_attribute_label', $name, $product);
                if ($this->wcValue($attribute, 'is_taxonomy') === '1') {
                    $values = $this->wcCall('wc_get_product_terms', $post->ID, $name, ['fields' => 'names']);
                } else {
                    $values = $this->wcCall([$attribute, 'get_options']);
                }
                $names = [];
                foreach ((is_array($values) ? $values : []) as $value) {
                    if (is_scalar($value) && ((string)$value !== '')) {
                        $names[] = (string)$value;
                    }
                }
                $attributes[] = [
                    'name' => (is_scalar($label) && ((string)$label !== '')) ? (string)$label : $name,
                    'values' => $names,
                    'variation' => $forVariation ? 1 : 0,
                ];
            }
            $out['attributes'] = $attributes;

            return $out;
        }

        /**
         * What the post is made with: a page builder (by its own mark of the post), the block editor or the classic one.
         * The marks: Elementor "_elementor_edit_mode" (as in updatePost()), Beaver Builder "_fl_builder_enabled",
         * SiteOrigin "panels_data", Brizy "brizy_enabled"; Divi and WPBakery keep their shortcodes in post_content.
         * @param WP_Post $post
         * @return string
         */
        private function postEditor($post)
        {
            $id = (int)$post->ID;
            if (get_post_meta($id, '_elementor_edit_mode', true) === 'builder') {
                return 'elementor';
            }
            if (!empty(get_post_meta($id, '_fl_builder_enabled', true))) {
                return 'beaver';
            }
            if (!empty(get_post_meta($id, 'brizy_enabled', true))) {
                return 'brizy';
            }
            if (!empty(get_post_meta($id, 'panels_data', true))) {
                return 'siteorigin';
            }
            $content = $post->post_content;
            if ((strpos($content, '[et_pb_section') !== false) || (strpos($content, '<!-- wp:divi/') !== false)) {
                return 'divi';
            }
            if (strpos($content, '[vc_row') !== false) {
                return 'wpbakery';
            }
            if (strpos($content, '<!-- wp:') !== false) {
                return 'blocks';
            }
            return 'classic';
        }

        /**
         * Operations with a key (1.17.0): publish_once, patch_post, undo_patch, get_op. A key is run at most once: its row
         * seowriting_op_<key> in the options table is taken by one INSERT IGNORE before anything is done, and a repeat of the
         * key gets the answer of the first run. The rows are read and written with $wpdb only (not get_option(): no option
         * cache, no autoload). The value is JSON that opens with {"t":<10 digits>,"s":"<state>" - the time the key was last
         * used and its state - so the clean-up can select by them in SQL (opCleanUp()).
         * The old actions (post, update_post, get_changes ...) do not use any of this.
         */
        const OP_PREFIX = 'seowriting_op_';
        const OP_POST_META = '_seowriting_op';
        const OP_KEEP_SECONDS = 7776000; // 90 days after the last use: then the copy "before" of an edit is erased
        const OP_FORGET_SECONDS = 31536000; // a year after the last use: the row is deleted
        const OP_MAX_CONTENT = 2097152; // 2 MB of post_content at most: the copy "before" goes into the row
        const OP_MAX_EDITS = 50;
        const OP_MAX_PIECE = 524288;
        // elements whose content a browser reads as text, not as HTML
        const PATCH_TEXT_ELEMENTS = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript', 'plaintext'];

        /**
         * A scalar field of a decoded row or answer as a string ('' when it is absent or not a scalar)
         * @param mixed $data
         * @param string $key
         * @return string
         */
        private function opStr($data, $key)
        {
            return (is_array($data) && isset($data[$key]) && is_scalar($data[$key])) ? (string)$data[$key] : '';
        }

        /**
         * A numeric field of a decoded row or answer as an int (0 when it is absent or not a number)
         * @param mixed $data
         * @param string $key
         * @return int
         */
        private function opInt($data, $key)
        {
            return (is_array($data) && isset($data[$key]) && is_numeric($data[$key])) ? (int)$data[$key] : 0;
        }

        /**
         * The key of an operation from a request field: 8-64 characters A-Z a-z 0-9 _ -, '' when it is not one
         * @param array<mixed> $data
         * @param string $field
         * @return string
         */
        private function opKey($data, $field = 'op_key')
        {
            $key = $this->changesParam($data, $field);
            return preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key) ? $key : '';
        }

        /**
         * @param array<string, mixed> $record
         * @return string
         */
        private function opJson($record)
        {
            $time = isset($record['t']) ? $this->opInt($record, 't') : time();
            $state = isset($record['s']) ? $this->opStr($record, 's') : 'started';
            unset($record['t'], $record['s']);
            $rest = wp_json_encode($record, JSON_UNESCAPED_SLASHES);
            if (!is_string($rest) || (strlen($rest) < 2)) {
                $rest = '{}';
            }
            // fixed head: {"t":1765000000,"s":"done" - SUBSTRING(option_value, 6, 10) is the time, from 22 the state
            return '{"t":' . sprintf('%010d', $time) . ',"s":' . wp_json_encode($state)
                . (($rest === '{}') ? '}' : (',' . substr($rest, 1)));
        }

        /**
         * The row of a key: null when there is none
         * @param string $key
         * @return array<string, mixed>|null
         */
        private function opRead($key)
        {
            global $wpdb;
            $value = $wpdb->get_var($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
                self::OP_PREFIX . $key
            ));
            if (!is_string($value)) {
                return null;
            }
            $record = json_decode($value, true);
            return is_array($record) ? $record : ['t' => 0, 's' => 'failed', 'a' => '', 'answer' => ['result' => 0, 'error' => 'op_broken']];
        }

        /**
         * Takes a key: true only for the one request whose INSERT made the row
         * @param string $key
         * @param array<string, mixed> $record
         * @return bool
         */
        private function opClaim($key, $record)
        {
            global $wpdb;
            $rs = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                self::OP_PREFIX . $key,
                $this->opJson($record)
            ));
            return $rs === 1;
        }

        /**
         * @param string $key
         * @param array<string, mixed> $record
         * @return bool
         */
        private function opWrite($key, $record)
        {
            global $wpdb;
            $record['t'] = time();
            $rs = $wpdb->update($wpdb->options, ['option_value' => $this->opJson($record)], ['option_name' => self::OP_PREFIX . $key]);
            return $rs !== false;
        }

        /**
         * The key was used: its time is now (the rest of the row is not read or rewritten)
         * @param string $key
         * @return void
         */
        private function opTouch($key)
        {
            global $wpdb;
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = CONCAT(%s, SUBSTRING(option_value, 16))"
                . " WHERE option_name = %s AND option_value LIKE %s",
                '{"t":' . sprintf('%010d', time()),
                self::OP_PREFIX . $key,
                $wpdb->esc_like('{"t":') . '%'
            ));
        }

        /**
         * At most 20 rows a call: 90 days after the last use a row keeps only its state "expired" (about 200 bytes, the copy
         * "before" and the answer are erased); a year after it is deleted
         * @return void
         */
        private function opCleanUp()
        {
            global $wpdb;
            $like = $wpdb->esc_like(self::OP_PREFIX) . '%';
            $now = time();
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND SUBSTRING(option_value, 6, 10) < %s LIMIT 20",
                $like,
                sprintf('%010d', $now - self::OP_FORGET_SECONDS)
            ));
            $names = $wpdb->get_col($wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s"
                . " AND SUBSTRING(option_value, 6, 10) < %s AND SUBSTRING(option_value, 22, 7) <> 'expired' LIMIT 20",
                $like,
                sprintf('%010d', $now - self::OP_KEEP_SECONDS)
            ));
            if (!is_array($names)) {
                return;
            }
            foreach ($names as $name) {
                $name = is_scalar($name) ? (string)$name : '';
                $key = substr($name, strlen(self::OP_PREFIX));
                $record = $this->opRead($key);
                if (!is_array($record)) {
                    continue;
                }
                $tomb = [
                    't' => $this->opInt($record, 't'),
                    's' => 'expired',
                    'a' => isset($record['a']) ? $record['a'] : '',
                    'was' => isset($record['s']) ? $record['s'] : '',
                    'post_id' => $this->opInt($record, 'post_id'),
                ];
                // the time stays the old one: the row is deleted a year after its last use
                $wpdb->update($wpdb->options, ['option_value' => $this->opJson($tomb)], ['option_name' => $name]);
            }
        }

        /**
         * The answer to a key that already has a row
         * @param array<string, mixed> $record
         * @param string $action
         * @return array<string, mixed>
         */
        private function opRepeat($record, $action)
        {
            $state = $this->opStr($record, 's');
            if (!isset($record['a']) || ($record['a'] !== $action)) {
                return ['result' => 0, 'error' => 'bad_key', 'reason' => 'key_of_other_action'];
            }
            if ($state === 'started') {
                return ['result' => 0, 'error' => 'op_in_progress', 'since' => $this->opInt($record, 'since')];
            }
            if ($state === 'expired') {
                return ['result' => 0, 'error' => 'op_expired'];
            }
            $answer = (isset($record['answer']) && is_array($record['answer'])) ? $record['answer'] : ['result' => 0, 'error' => 'op_broken'];
            $answer['repeat'] = 1;
            return $answer;
        }

        /**
         * A post as it is stored, read past every cache
         * @param int $post_id
         * @return array<string, string>|null
         */
        private function opPostRow($post_id)
        {
            global $wpdb;
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT ID, post_type, post_status, post_password, post_title, post_excerpt, post_content, post_modified_gmt, post_name"
                . " FROM {$wpdb->posts} WHERE ID = %d",
                $post_id
            ), ARRAY_A);
            if (!is_array($row)) {
                return null;
            }
            $out = [];
            foreach ($row as $k => $v) {
                $out[(string)$k] = is_scalar($v) ? (string)$v : '';
            }
            return $out;
        }

        /**
         * Runs $callback with the WordPress filters that clean the fields of a post on saving taken off, and puts back exactly
         * the ones that were there. Saved without a logged-in user, the whole post_content goes through KSES: the scripts,
         * forms and embeds the owner put into an old post would be cut. Only for patchPost() and undoPatch(), after every new
         * piece was checked (patchPieceClean()).
         * @template T
         * @param callable(): T $callback
         * @return T
         */
        private function withRawSave($callback)
        {
            global $wp_filter;
            $hooks = ['title_save_pre', 'content_save_pre', 'excerpt_save_pre', 'content_filtered_save_pre'];
            // the hooks as they are (WP_Hook objects since WordPress 4.7, arrays before): put back whole after the save, so
            // the callbacks come back in their own order, not added again at the end of their priority
            $saved = [];
            foreach ($hooks as $hook) {
                $saved[$hook] = (is_array($wp_filter) && isset($wp_filter[$hook]))
                    ? (is_object($wp_filter[$hook]) ? clone $wp_filter[$hook] : $wp_filter[$hook])
                    : null;
                foreach (['wp_filter_kses', 'wp_filter_post_kses', 'wp_targeted_link_rel', 'wp_filter_global_styles_post'] as $fn) {
                    $priority = has_filter($hook, $fn);
                    if (is_int($priority)) {
                        remove_filter($hook, $fn, $priority);
                    }
                }
            }
            try {
                return $callback();
            } finally {
                foreach ($saved as $hook => $value) {
                    if (is_null($value)) {
                        unset($wp_filter[$hook]);
                    } else {
                        $wp_filter[$hook] = $value;
                    }
                }
            }
        }

        /**
         * Writes the content, title and excerpt of a post as they are given, byte for byte, and reads back what was stored.
         * First as an ordinary update (hooks, revision, caches of the site); when the stored content differs and $force is
         * set, straight into the posts table (the restore of the copy "before").
         * @param int $post_id
         * @param array<string, string> $fields post_content, post_title, post_excerpt
         * @param bool $force
         * @return array<string, string>|null the stored row
         */
        private function opSave($post_id, $fields, $force)
        {
            global $wpdb;
            $update = [
                'ID' => $post_id,
                'post_content' => $fields['post_content'],
                'post_title' => $fields['post_title'],
                'post_excerpt' => $fields['post_excerpt'],
            ];
            $this->withRawSave(function () use ($update) {
                return wp_update_post(wp_slash($update), true);
            });
            $row = $this->opPostRow($post_id);
            if ($force && (!is_array($row) || !$this->opSame($row, $fields))) {
                $wpdb->update($wpdb->posts, $fields, ['ID' => $post_id]);
                clean_post_cache($post_id);
                $row = $this->opPostRow($post_id);
            }
            return $row;
        }

        /**
         * Two minutes for a save, where the host lets a script ask for them (a switched-off set_time_limit() is an error
         * in PHP 8, and the key of the operation would stay "started")
         * @return void
         */
        private function opTimeLimit()
        {
            if (function_exists('set_time_limit')) {
                @set_time_limit(120);
            }
        }

        /**
         * @param array<string, string> $row
         * @param array<string, string> $fields
         * @return bool
         */
        private function opSame($row, $fields)
        {
            foreach ($fields as $k => $v) {
                if (!isset($row[$k]) || ($row[$k] !== $v)) {
                    return false;
                }
            }
            return true;
        }

        /**
         * A post that may be patched: [row, ''] or [null, error]
         * @param int $post_id
         * @return array{0: array<string, string>|null, 1: string, 2: string}
         */
        private function opPatchablePost($post_id)
        {
            $row = ($post_id > 0) ? $this->opPostRow($post_id) : null;
            if (!is_array($row) || !in_array($row['post_type'], $this->getPostTypes(), true)) {
                return [null, 'post_not_found', ''];
            }
            if ($row['post_status'] !== 'publish') {
                return [null, 'not_published', ''];
            }
            if ($row['post_password'] !== '') {
                return [null, 'password', ''];
            }
            $post = get_post($post_id);
            $editor = ($post instanceof WP_Post) ? $this->postEditor($post) : 'classic';
            if (!in_array($editor, ['blocks', 'classic'], true)) {
                // Elementor and the other page builders show their own data, not post_content (Elementor: patch_elementor)
                return [null, 'page_builder', $editor];
            }
            if (strlen($row['post_content']) > self::OP_MAX_CONTENT) {
                return [null, 'too_large', ''];
            }
            return [$row, '', ''];
        }

        /**
         * The places of an HTML text where a new piece must not start or end: every tag, every comment and every element
         * whose content is not HTML (script, style, textarea, iframe ...), each as [its first byte, the byte after its
         * last one], in order. A piece put inside one of them is not read by a browser as the HTML that patchPieceClean()
         * checked: inside a tag it is an attribute, inside a script it is code. Tags are read as a browser reads them (a
         * ">" in a quoted attribute value does not end the tag). $open: the text ends inside a place that is not closed.
         * @param string $html
         * @param bool $open
         * @return array<int, array{0: int, 1: int}>
         */
        private function patchMarkupZones($html, &$open)
        {
            $open = false;
            $zones = [];
            $len = strlen($html);
            $p = 0;
            while ($p < $len) {
                $lt = strpos($html, '<', $p);
                if ($lt === false) {
                    break;
                }
                if (substr($html, $lt, 4) === '<!--') {
                    $close = strpos($html, '-->', $lt + 4);
                    $end = ($close === false) ? $len : ($close + 3);
                    $open = ($close === false);
                    $zones[] = [$lt, $end];
                    $p = $end;
                    continue;
                }
                if (!preg_match('#\G<(?:(/?)([a-zA-Z][^ \t\n\r\f/>]*)|[!?/])#', $html, $m, 0, $lt)) {
                    // a "<" of the text
                    $p = $lt + 1;
                    continue;
                }
                if (!isset($m[2])) {
                    // <!doctype ...>, <?...>, </ ...>: to the first ">"
                    $close = strpos($html, '>', $lt);
                    $end = ($close === false) ? $len : ($close + 1);
                    $open = ($close === false);
                    $zones[] = [$lt, $end];
                    $p = $end;
                    continue;
                }
                $end = $this->patchTagEnd($html, $lt + strlen($m[0]));
                $open = ($end < 0);
                $end = $open ? $len : $end;
                $name = strtolower($m[2]);
                if (!$open && ($m[1] === '') && in_array($name, self::PATCH_TEXT_ELEMENTS, true)) {
                    // the content of the element is text for a browser, to its closing tag
                    $open = true;
                    $from = $end;
                    $end = $len;
                    while (($name !== 'plaintext') && (($at = stripos($html, '</' . $name, $from)) !== false)) {
                        $after = $at + 2 + strlen($name);
                        if (($after >= $len) || (strpos(" \t\n\r\f/>", $html[$after]) !== false)) {
                            $stop = $this->patchTagEnd($html, $after);
                            $open = ($stop < 0);
                            $end = $open ? $len : $stop;
                            break;
                        }
                        $from = $after;
                    }
                }
                $zones[] = [$lt, $end];
                $p = $end;
            }
            return $zones;
        }

        /**
         * The byte after the ">" that ends a tag, read from $q (a place after the name of the tag) as a browser reads
         * attributes: a quoted value runs to its closing quote, whatever is inside. -1 when the tag does not end.
         * @param string $html
         * @param int $q
         * @return int
         */
        private function patchTagEnd($html, $q)
        {
            $ws = " \t\n\r\f";
            $len = strlen($html);
            while ($q < $len) {
                $q += strspn($html, $ws . '/', $q);
                if ($q >= $len) {
                    break;
                }
                if ($html[$q] === '>') {
                    return $q + 1;
                }
                // the name of an attribute (a "=" that opens it belongs to the name)
                $q += 1 + strcspn($html, $ws . '/>=', $q + 1);
                $q += strspn($html, $ws, $q);
                if (($q < $len) && ($html[$q] === '=')) {
                    $q++;
                    $q += strspn($html, $ws, $q);
                    if ($q >= $len) {
                        break;
                    }
                    if (($html[$q] === '"') || ($html[$q] === "'")) {
                        $close = strpos($html, $html[$q], $q + 1);
                        if ($close === false) {
                            break;
                        }
                        $q = $close + 1;
                    } else {
                        $q += strcspn($html, $ws . '>', $q);
                    }
                }
            }
            return -1;
        }

        /**
         * One tag of a new piece, read strictly from its "<" at $lt: <name attribute="value" attribute='value'
         * attribute=value attribute> or </name>, a space between attributes, no attribute twice, no "<" or ">" inside.
         * Such a tag is read the same way by every browser and by the cleaning of WordPress. [token, the byte after the
         * tag] or null when the tag is not of this form.
         * @param string $html
         * @param int $lt
         * @return array{0: string, 1: int}|null
         */
        private function patchStrictTag($html, $lt)
        {
            $ws = " \t\n\r\f";
            $letters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
            $len = strlen($html);
            $q = $lt + 1;
            $closing = (($q < $len) && ($html[$q] === '/'));
            if ($closing) {
                $q++;
            }
            $n = strspn($html, $letters . '0123456789-', $q);
            if (($n === 0) || (strspn($html, $letters, $q, 1) !== 1)) {
                return null;
            }
            $name = strtolower(substr($html, $q, $n));
            $q += $n;
            $attrs = [];
            while (true) {
                $space = strspn($html, $ws, $q);
                $q += $space;
                if ($q >= $len) {
                    return null;
                }
                if ($html[$q] === '>') {
                    $q++;
                    break;
                }
                if (!$closing && (substr($html, $q, 2) === '/>')) {
                    $q += 2;
                    break;
                }
                if ($closing || ($space === 0)) {
                    return null;
                }
                $n = strspn($html, $letters . '0123456789_:.-', $q);
                if (($n === 0) || (strspn($html, $letters . '_:', $q, 1) !== 1)) {
                    return null;
                }
                $attr = strtolower(substr($html, $q, $n));
                $q += $n;
                if (isset($attrs[$attr])) {
                    return null;
                }
                $value = '';
                $r = $q + strspn($html, $ws, $q);
                if (($r < $len) && ($html[$r] === '=')) {
                    $r++;
                    $r += strspn($html, $ws, $r);
                    if ($r >= $len) {
                        return null;
                    }
                    if (($html[$r] === '"') || ($html[$r] === "'")) {
                        $close = strpos($html, $html[$r], $r + 1);
                        if ($close === false) {
                            return null;
                        }
                        $value = substr($html, $r + 1, $close - $r - 1);
                        if (strpbrk($value, '<>') !== false) {
                            return null;
                        }
                        $r = $close + 1;
                    } else {
                        $n = strcspn($html, $ws . '"\'=<>`', $r);
                        if (($n === 0) || ($r + $n >= $len) || (strpos($ws . '>', $html[$r + $n]) === false)) {
                            return null;
                        }
                        $value = substr($html, $r, $n);
                        $r += $n;
                    }
                    $q = $r;
                }
                $attrs[$attr] = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
            }
            ksort($attrs);
            return ['t' . ($closing ? '/' : '') . $name . ' ' . (string)wp_json_encode($attrs), $q];
        }

        /**
         * A new piece as tags (name, closing, attributes) and text, so that two forms of the same HTML compare equal:
         * attribute order and quotes, "/>" and entities do not matter, a removed tag, attribute or word does.
         * Every "<" that can open a tag must open a tag of the strict form (patchStrictTag()) or a comment <!-- ... -->:
         * null when one does not - such a piece could be read in one way by the cleaning of WordPress and in another by
         * a browser, so it is not written.
         * @param string $html
         * @return array<int, string>|null
         */
        private function patchTokens($html)
        {
            $out = [];
            $text = '';
            $len = strlen($html);
            $p = 0;
            while ($p < $len) {
                $lt = strpos($html, '<', $p);
                if ($lt === false) {
                    $text .= substr($html, $p);
                    break;
                }
                if (($lt + 1 >= $len) || (strspn($html, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ/!?', $lt + 1, 1) !== 1)) {
                    // a "<" of the text
                    $text .= substr($html, $p, $lt + 1 - $p);
                    $p = $lt + 1;
                    continue;
                }
                $text .= substr($html, $p, $lt - $p);
                if (substr($html, $lt, 4) === '<!--') {
                    $close = strpos($html, '-->', $lt + 4);
                    $inner = ($close === false) ? '' : substr($html, $lt + 4, $close - $lt - 4);
                    // <!--> and <!---> are whole comments for a browser, "--!>" ends one too
                    if (($close === false) || (substr($html, $lt + 4, 1) === '>') || (substr($html, $lt + 4, 2) === '->') || (strpos($inner, '--!>') !== false)) {
                        return null;
                    }
                    $token = 'c' . trim($inner);
                    $next = $close + 3;
                } else {
                    $tag = $this->patchStrictTag($html, $lt);
                    if (!is_array($tag)) {
                        return null;
                    }
                    $token = $tag[0];
                    $next = $tag[1];
                }
                if ($text !== '') {
                    $out[] = 's' . html_entity_decode($text, ENT_QUOTES, 'UTF-8');
                    $text = '';
                }
                $out[] = $token;
                $p = $next;
            }
            if ($text !== '') {
                $out[] = 's' . html_entity_decode($text, ENT_QUOTES, 'UTF-8');
            }
            return $out;
        }

        /**
         * A new piece is written only when the cleaning of update_post would remove nothing from it: no script or style,
         * no tag, attribute or protocol WordPress does not allow in posts, no iframe but YouTube / Vimeo. And only when
         * it is read one way by everyone: strict tags (patchTokens()), every tag, comment and text element closed
         * @param string $html
         * @return bool
         */
        private function patchPieceClean($html)
        {
            $tokens = $this->patchTokens($html);
            $open = false;
            $this->patchMarkupZones($html, $open);
            if (!is_array($tokens) || $open) {
                return false;
            }
            $raw = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $html);
            $clean = wp_kses(is_string($raw) ? $raw : '', $this->updateAllowedHtml());
            $clean = $this->removeForeignIframes($clean);
            return ($clean === $html) || ($this->patchTokens($clean) === $tokens);
        }

        /**
         * Images of a new piece must already be on this site (new images are not downloaded by a patch)
         * @param string $html
         * @return bool
         */
        private function patchImagesLocal($html)
        {
            if (!preg_match_all('#<(?:img|source)\b[^>]*>#i', $html, $tags)) {
                return true;
            }
            foreach ($tags[0] as $tag) {
                if (preg_match_all('#\s(src|srcset)\s*=\s*(?:(["\'])(.*?)\2|([^\s"\'>]+))#is', $tag, $attrs, PREG_SET_ORDER)) {
                    foreach ($attrs as $attr) {
                        $value = isset($attr[4]) ? $attr[4] : (isset($attr[3]) ? $attr[3] : '');
                        $urls = (strtolower($attr[1]) === 'srcset') ? preg_split('#\s*,\s*#', trim($value)) : [$value];
                        foreach (is_array($urls) ? $urls : [] as $item) {
                            $url = preg_replace('#\s.*$#s', '', trim((string)$item));
                            if (is_string($url) && ($url !== '') && !$this->isLocalImage(html_entity_decode($url, ENT_QUOTES, 'UTF-8'))) {
                                return false;
                            }
                        }
                    }
                }
            }
            return true;
        }

        /**
         * The edits of a patch: a JSON list of {at, cut, put} on the bytes of the current post_content.
         * Returns [edits sorted by "at" descending, ''] or [[], error, index of the edit]
         * @param string $json
         * @param string $content
         * @return array{0: array<int, array{at: int, cut: int, put: string, i: int}>, 1: string, 2: int}
         */
        private function patchEdits($json, $content)
        {
            $list = json_decode($json, true);
            if (!is_array($list) || (count($list) === 0) || (count($list) > self::OP_MAX_EDITS) || (array_keys($list) !== range(0, count($list) - 1))) {
                return [[], 'bad_edits', -1];
            }
            $len = strlen($content);
            $open = false;
            $zones = $this->patchMarkupZones($content, $open);
            if ($open && (count($zones) > 0)) {
                // the post ends inside a tag, a comment or a script that is not closed: a piece put at the very end is inside it too
                $last = count($zones) - 1;
                $zones[$last] = [$zones[$last][0], $len + 1];
            }
            $edits = [];
            foreach ($list as $i => $e) {
                if (!is_array($e) || !isset($e['at'], $e['cut'], $e['put']) || !is_int($e['at']) || !is_int($e['cut']) || !is_string($e['put'])) {
                    return [[], 'bad_edits', $i];
                }
                $at = $e['at'];
                $cut = $e['cut'];
                $put = $e['put'];
                if (($at < 0) || ($cut < 0) || ($at + $cut > $len) || (($cut === 0) && ($put === ''))
                    || (strlen($put) > self::OP_MAX_PIECE) || !preg_match('//u', $put)
                ) {
                    return [[], 'bad_edits', $i];
                }
                // a cut inside a UTF-8 character
                foreach ([$at, $at + $cut] as $p) {
                    if (($p < $len) && ((ord($content[$p]) & 0xC0) === 0x80)) {
                        return [[], 'bad_edits', $i];
                    }
                }
                // a cut inside a tag, a comment or the text of a script: the new piece would be read there as an attribute
                // or as code, not as the HTML that was checked
                foreach ($zones as $zone) {
                    if ($zone[0] >= $at + $cut) {
                        break;
                    }
                    if ((($at > $zone[0]) && ($at < $zone[1])) || (($at + $cut > $zone[0]) && ($at + $cut < $zone[1]))) {
                        return [[], 'bad_edits', $i];
                    }
                }
                $edits[] = ['at' => $at, 'cut' => $cut, 'put' => $put, 'i' => $i];
            }
            usort($edits, function ($a, $b) {
                return $a['at'] - $b['at'];
            });
            $end = -1;
            $prev = -1;
            foreach ($edits as $e) {
                // no overlap, no two edits at one place
                if (($e['at'] < $end) || ($e['at'] === $prev)) {
                    return [[], 'bad_edits', $e['i']];
                }
                $end = $e['at'] + $e['cut'];
                $prev = $e['at'];
            }
            $out = [];
            foreach (array_reverse($edits) as $e) {
                $out[] = ['at' => $e['at'], 'cut' => $e['cut'], 'put' => $e['put'], 'i' => $e['i']];
            }
            /** @var array<int, array{at: int, cut: int, put: string, i: int}> $out */
            return [$out, '', -1];
        }

        /**
         * Webhook action "publish_once": the action "post" (publishPost(), not changed) for a new post, run at most once per
         * key. The new post gets the meta _seowriting_op = key at once, inside wp_insert_post(), so get_op finds it even when
         * the request broke off after that.
         * @param array<string, mixed> $settings
         * @param array<mixed> $data
         * @return array<string, mixed>
         */
        private function publishOnce($settings, $data)
        {
            $key = $this->opKey($data);
            if ($key === '') {
                return ['result' => 0, 'error' => 'bad_key'];
            }
            if (isset($data['post_id'])) {
                return ['result' => 0, 'error' => 'bad_request', 'reason' => 'post_id'];
            }
            $this->opCleanUp();
            $record = ['t' => time(), 's' => 'started', 'a' => 'publish_once', 'since' => time(), 'post_id' => 0];
            if (!$this->opClaim($key, $record)) {
                $old = $this->opRead($key);
                return is_array($old) ? $this->opRepeat($old, 'publish_once') : ['result' => 0, 'error' => 'op_store_failed'];
            }

            $marked = 0;
            // the type of the post publishPost() makes: a menu item or another post a site adds by itself is not marked
            $type = (isset($data['post_type']) && is_scalar($data['post_type'])) ? (string)$data['post_type'] : 'post';
            $marker = function ($post_id, $post, $update) use ($key, $type, &$marked) {
                if (($marked === 0) && !$update && ($post instanceof WP_Post) && ($post->post_type === $type)) {
                    $marked = (int)$post_id;
                    add_post_meta($marked, self::OP_POST_META, $key);
                }
            };
            add_action('wp_insert_post', $marker, 10, 3);
            try {
                $rs = $this->withImportKses(function () use ($settings, $data) {
                    return $this->publishPost(isset($settings['user_id']) ? $settings['user_id'] : 0, $data);
                });
            } finally {
                remove_action('wp_insert_post', $marker, 10);
            }

            $ok = ($this->opInt($rs, 'result') === 1);
            $record['s'] = $ok ? 'done' : 'failed';
            $record['post_id'] = $ok ? $this->opInt($rs, 'post_id') : $marked;
            $record['answer'] = is_array($rs) ? $rs : ['result' => 0, 'error' => 'publish_failed'];
            $this->opWrite($key, $record);
            return $record['answer'];
        }

        /** @return array<string, int|string> */
        private function editSupport()
        {
            $ready = $this->canLockEdit() ? 1 : 0;
            return ['safe_protocol' => 2, 'safe_patch' => $ready, 'safe_link' => $ready,
                'safe_actions' => 1, 'build' => '1170-sw-20261216-2'];
        }

        /** @return bool */
        private function canLockEdit()
        {
            global $wpdb;
            $engines = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
                 AND table_name IN (%s,%s,%s) AND engine='InnoDB'", $wpdb->posts, $wpdb->postmeta, $wpdb->options));
            return (int)$engines === 3 && (string)$wpdb->get_var('SELECT @@session.autocommit') === '1';
        }

        /**
         * Called with both posts and their metadata locked. No HTTP lookups.
         * @param int $source
         * @param array{id:int,url:string,source_url:string,title:string,sha256:string,words:string} $guard
         * @return bool
         */
        private function linkCurrent($source, $guard)
        {
            foreach ([$source => 'source_url', $guard['id'] => 'url'] as $post => $key) {
                wp_cache_delete($post, 'posts');
                wp_cache_delete($post, 'post_meta');
                $row = $this->opPostRow($post);
                if (!$row || $row['post_type'] !== 'post' || $row['post_status'] !== 'publish'
                    || $row['post_password'] !== '' || get_post_meta($post, '_elementor_edit_mode', true) === 'builder'
                    || get_permalink($post) !== $guard[$key]) return false;
                if ($key === 'url' && ($row['post_title'] !== $guard['title']
                    || hash('sha256', $row['post_content']) !== $guard['sha256'])) return false;
            }
            return true;
        }

        /**
         * Only webhook dispatch calls this wrapper. Never join a caller's transaction.
         * @param 'patchLink'|'patchPost'|'patchHead'|'patchElementor'|'undoPatch'|'undoElementor' $method
         * @param array<string,string> $data
         * @return array<string,mixed>
         */
        private function lockedEdit($method, $data)
        {
            global $wpdb;
            $no = ['result' => 0, 'error' => 'edit_lock_unavailable'];
            $undo = strpos($method, 'undo') === 0;
            if ($undo) {
                $of = $this->opKey($data, 'undo_of');
                $old = $of !== '' ? $this->opRead($of) : null;
                // Preserve legacy receipts for inspection. They cannot prove
                // that the owner left the excerpt, slug and SEO untouched.
                if (is_array($old) && ($old['s'] ?? '') === 'done' && !isset($old['original_head'])) {
                    return ['result' => 0, 'error' => 'legacy_review_required'];
                }
                $id = is_array($old) ? $this->opInt($old, 'post_id') : 0;
            } else {
                $id = (int)($data['post_id'] ?? 0);
            }
            if ($id <= 0 || !$this->canLockEdit()) {
                return $no;
            }
            if (!$undo && (!isset($data['expected_head']) || !isset($data['expected_after']))) {
                return ['result' => 0, 'error' => 'edit_proof_required'];
            }
            $link = $method === 'patchLink';
            $ids = [$id];
            $changed = ['result'=>0, 'error'=>'link_changed'];
            if ($link) {
                if (!is_string($data['link_guard'] ?? null) || isset($data['head_json'])) return $changed;
                $guard = json_decode($data['link_guard'], true);
                if (!is_array($guard) || !is_int($guard['id'] ?? null) || $guard['id'] <= 0 || $guard['id'] === $id) return $changed;
                foreach (['url','title','sha256','source_url','words'] as $key) {
                    if (!is_string($guard[$key] ?? null) || trim($guard[$key]) === '') return $changed;
                }
                /** @var array{id:int,url:string,source_url:string,title:string,sha256:string,words:string} $guard */
                if ($guard['url'] === $guard['source_url'] || !parse_url($guard['url'], PHP_URL_HOST)
                    || parse_url($guard['url'], PHP_URL_HOST) !== parse_url($guard['source_url'], PHP_URL_HOST)
                    || strpbrk($guard['words'], '<>') !== false) return $changed;
                $ids[] = $guard['id'];
                sort($ids, SORT_NUMERIC);
            }
            // SET TRANSACTION applies only to the next transaction and fails inside an
            // existing one. Never START there: that would commit the caller's changes.
            $previous = $wpdb->suppress_errors(true);
            try {
                $ready = $wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') !== false;
            } finally {
                $wpdb->suppress_errors($previous);
            }
            if (!$ready || false === $wpdb->query('START TRANSACTION')) {
                return $no;
            }
            $finished = false;
            try {
                $mark = 'sw_edit_' . bin2hex(random_bytes(10));
                if (false === $wpdb->query('SAVEPOINT ' . $mark)) return $no;
                // Lock in the same order for A -> B and B -> A.
                foreach ($ids as $locked) {
                    if ((int)$wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $locked)) !== $locked
                        || false === $wpdb->query($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d FOR UPDATE", $locked))) {
                        return $link ? $changed : $no;
                    }
                }
                if ($link && !$this->linkCurrent($id, $guard)) return $changed;
                clean_post_cache($id);
                wp_cache_delete($id, 'post_meta');
                $row = $this->opPostRow($id);
                if (!$row) return $no;
                $before = $this->headRead($id, $row);
                if ($undo && !$this->opRead($this->opKey($data))) {
                    $old=$this->opRead($of);
                    if (!isset($old['saved_head']) || $old['saved_head']!==$this->headSha($before)
                        || $row['post_status']!=='publish' || $row['post_password']!==''
                        || ($old['saved_slug']??'')!==($row['post_name']??'')
                        || ($old['saved_excerpt']??'')!==hash('sha256',$row['post_excerpt'])) {
                        return ['result'=>0,'error'=>'changed_since'];
                    }
                }
                if (!$undo) {
                    if ($data['expected_head'] !== $this->headSha($before)) {
                        $old = $this->opRead($this->opKey($data));
                        if (!$old) return ['result'=>0,'error'=>'head_mismatch'];
                    }
                    if (!preg_match('/^[a-f0-9]{64}$/D', $data['expected_after'])) return $no;
                }
                // A key represents a particular operation, never proof of today's content.
                $payload = array_intersect_key($data, array_flip(['post_id','undo_of','base_sha256',
                    'expected_after','expected_head','link_guard','edits_json','ops_json','head_json']));
                ksort($payload);
                $fingerprint = hash('sha256', $method . wp_json_encode($payload));
                // Record the intended head before calling WordPress, even if a hook
                // commits early. Only a completed transaction adds request_sha.
                $target = $before;
                if (!$undo && isset($data['head_json'])) {
                    $fields = json_decode($data['head_json'], true);
                    if (!is_array($fields)) return ['result'=>0,'error'=>'bad_head'];
                    foreach (['title','seo_title','seo_description'] as $field) {
                        if (!isset($fields[$field])) continue;
                        if (!is_string($fields[$field])) return ['result'=>0,'error'=>'bad_head'];
                        $target[$field] = $fields[$field];
                    }
                }
                $data['_edit_guard'] = ['original_head'=>$this->headSha($before),
                    'saved_head'=>$undo ? ($old['original_head']??'') : $this->headSha($target),
                    'saved_slug'=>$row['post_name']??'', 'saved_excerpt'=>hash('sha256',$row['post_excerpt'])];
                $answer = $link ? $this->patchPost($data) : $this->$method($data);
                if ($link && !empty($answer['result']) && !$this->linkCurrent($id, $guard)) {
                    $answer = $changed;
                }
                // WordPress hooks may commit, roll back, or lose the connection. A
                // missing savepoint means the caller must reconcile the actual result.
                $previous = $wpdb->suppress_errors(true);
                try {
                    $intact = $wpdb->query('RELEASE SAVEPOINT ' . $mark) !== false;
                } finally {
                    $wpdb->suppress_errors($previous);
                }
                if (!$intact) return ['result'=>0,'error'=>'edit_transaction_lost'];
                if (empty($answer['result'])) return $answer;
                $record = $this->opRead($this->opKey($data));
                if (!$record || $record['s'] !== 'done' || $this->opInt($answer, 'post_id') !== $id
                    || (!$undo && $answer['after_sha256'] !== $data['expected_after'])) {
                    return ['result'=>0,'error'=>'edit_not_proven'];
                }
                if (!empty($answer['repeat'])) {
                    if (($record['request_sha'] ?? '') !== $fingerprint
                        || ($record['saved_head'] ?? '') !== $this->headSha($before)
                        || hash('sha256',$this->headText($id,$row)) !== $answer['after_sha256']
                        || $row['post_status'] !== 'publish' || $row['post_password'] !== ''
                        || ($record['saved_slug'] ?? '') !== ($row['post_name'] ?? '')
                        || ($record['saved_excerpt'] ?? '') !== hash('sha256',$row['post_excerpt'])) {
                        return ['result'=>0,'error'=>'edit_replay_conflict'];
                    }
                } else {
                    $actual = $this->opPostRow($id);
                    wp_cache_delete($id, 'post_meta');
                    if (!$actual || $actual['post_status'] !== 'publish' || $actual['post_password'] !== ''
                        || ($actual['post_name'] ?? '') !== ($row['post_name'] ?? '')
                        || $actual['post_type'] !== $row['post_type'] || $actual['post_excerpt'] !== $row['post_excerpt']
                        || hash('sha256', $this->headText($id, $actual)) !== $answer['after_sha256']) {
                        return ['result'=>0,'error'=>'edit_not_proven'];
                    }
                    if ($link) {
                        $wrap = '<a href="' . htmlspecialchars($guard['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8')
                            . '">' . $guard['words'] . '</a>';
                        if (substr_count($actual['post_content'], $wrap) !== 1
                            || str_replace($wrap, $guard['words'], $actual['post_content']) !== $row['post_content']) {
                            return $changed;
                        }
                    }
                    $saved = $this->headSha($this->headRead($id,$actual));
                    if ($saved !== ($undo ? ($old['original_head']??'') : $this->headSha($target))) {
                        return ['result'=>0,'error'=>'unexpected_head'];
                    }
                    $record['request_sha'] = $fingerprint;
                    $record['original_head'] = $this->headSha($before);
                    $record['saved_head'] = $saved;
                    $record['saved_slug'] = $actual['post_name'] ?? '';
                    $record['saved_excerpt'] = hash('sha256',$actual['post_excerpt']);
                    if (!$this->opWrite($this->opKey($data),$record)) return $no;
                }
                if (false === $wpdb->query('COMMIT')) {
                    return ['result'=>0,'error'=>'op_in_progress'];
                }
                $finished = true;
                return $answer;
            } finally {
                if (!$finished) $wpdb->query('ROLLBACK');
                if ($link) {
                    wp_cache_delete($guard['id'], 'posts');
                    wp_cache_delete($guard['id'], 'post_meta');
                }
                clean_post_cache($id);
                wp_cache_delete($id, 'post_meta');
                if ($finished && function_exists('wpsc_delete_post_cache')) {
                    // WP Super Cache empties a post once a request, at its save, before our COMMIT: a visitor who came in
                    // between put the old text back into the cache for half an hour
                    wpsc_delete_post_cache($id);
                }
            }
        }

        /**
         * Webhook action "patch_post": changes only the given pieces of the post_content of a published post (blocks or
         * classic), when it is still the version the edits were made for (base_sha256 = sha256 of post_content).
         * The new pieces must pass the cleaning of update_post unchanged; then the post is saved with the cleaning filters of
         * WordPress off (withRawSave()), so the rest of an old post (scripts, forms, embeds) stays byte for byte. The copy
         * "before" goes into the row of the key first. After the save the stored post must be exactly the new text with the
         * old title and excerpt; otherwise the copy "before" is put back and the answer is save_changed_other.
         * @param array<mixed> $data
         * @return array<string, mixed>
         */
        private function patchPost($data)
        {
            $key = $this->opKey($data);
            if ($key === '') {
                return ['result' => 0, 'error' => 'bad_key'];
            }
            $this->opCleanUp();
            $post_id = (isset($data['post_id']) && is_numeric($data['post_id'])) ? (int)$data['post_id'] : 0;
            $record = ['t' => time(), 's' => 'started', 'a' => 'patch_post', 'since' => time(), 'post_id' => $post_id] + (is_array($data['_edit_guard'] ?? null) ? $data['_edit_guard'] : []);
            if (!$this->opClaim($key, $record)) {
                $old = $this->opRead($key);
                return is_array($old) ? $this->opRepeat($old, 'patch_post') : ['result' => 0, 'error' => 'op_store_failed'];
            }
            $fail = function ($answer) use ($key, &$record) {
                $record['s'] = 'failed';
                $record['answer'] = $answer;
                if (!isset($answer['restored']) || ($answer['restored'] === 1)) {
                    // the post is as before: no copy to keep (a failed restore keeps it for a person)
                    unset($record['undo']);
                }
                $this->opWrite($key, $record);
                return $answer;
            };

            $base = strtolower($this->changesParam($data, 'base_sha256'));
            $json = (isset($data['edits_json']) && is_string($data['edits_json'])) ? $data['edits_json'] : '';
            if (!preg_match('/^[0-9a-f]{64}$/', $base) || ($json === '')) {
                return $fail(['result' => 0, 'error' => 'bad_request']);
            }
            list($row, $error, $editor) = $this->opPatchablePost($post_id);
            if (!is_array($row)) {
                return $fail(($editor !== '') ? ['result' => 0, 'error' => $error, 'editor' => $editor] : ['result' => 0, 'error' => $error]);
            }
            $content = $row['post_content'];
            $current = hash('sha256', $content);
            if ($current !== $base) {
                return $fail(['result' => 0, 'error' => 'version_mismatch', 'current_sha256' => $current]);
            }
            list($edits, $error, $index) = $this->patchEdits($json, $content);
            if ($error !== '') {
                return $fail(['result' => 0, 'error' => $error, 'index' => $index]);
            }
            $new = $content;
            foreach ($edits as $e) {
                if (!$this->patchPieceClean($e['put'])) {
                    return $fail(['result' => 0, 'error' => 'piece_cleaned', 'index' => $e['i']]);
                }
                if (!$this->patchImagesLocal($e['put'])) {
                    return $fail(['result' => 0, 'error' => 'foreign_image', 'index' => $e['i']]);
                }
                // from the end: the places of the edits before it do not move
                $new = substr($new, 0, $e['at']) . $e['put'] . substr($new, $e['at'] + $e['cut']);
            }
            if ($new === $content) {
                return $fail(['result' => 0, 'error' => 'bad_edits', 'reason' => 'no_change', 'index' => -1]);
            }
            // the head (title, SEO title, description): only when head_json is given
            $head = null;
            if (isset($data['head_json'])) {
                list($head, $error, $head_now) = $this->headPlan($data['head_json'], $post_id, $row);
                if (!is_array($head)) {
                    return $fail(($head_now !== '') ? ['result' => 0, 'error' => $error, 'current_head_sha256' => $head_now] : ['result' => 0, 'error' => $error]);
                }
            }

            $before = ['post_content' => $content, 'post_title' => $row['post_title'], 'post_excerpt' => $row['post_excerpt']];
            $after = hash('sha256', $new);
            if (isset($data['expected_after']) && $data['expected_after'] !== $after) {
                return $fail(['result'=>0,'error'=>'unexpected_result']);
            }
            $record['before_sha256'] = $current;
            $record['after_sha256'] = $after;
            $record['undo'] = [
                'content' => base64_encode($content),
                'title' => base64_encode($row['post_title']),
                'excerpt' => base64_encode($row['post_excerpt']),
            ];
            if (is_array($head)) {
                $record['undo']['head'] = ['seo_before' => $head['seo_before']];
                $record['head'] = ['seo' => $head['seo'], 'title' => $head['title'], 'seo_after' => $head['seo_after']];
            }
            if (!$this->opWrite($key, $record)) {
                return $fail(['result' => 0, 'error' => 'op_store_failed']);
            }

            $this->opTimeLimit();
            $want = ['post_content' => $new, 'post_title' => is_array($head) ? $head['title'] : $row['post_title'], 'post_excerpt' => $row['post_excerpt']];
            if (is_array($head)) {
                // the meta first: the save of the post that follows makes the SEO plugin read it again
                $this->headWriteMeta($post_id, $head['seo_after']);
            }
            $saved = $this->opSave($post_id, $want, false);
            if (!is_array($saved) || !$this->opSame($saved, $want) || ($saved['post_status'] !== 'publish')
                || (is_array($head) && !$this->headMetaIs($post_id, $head['seo_after']))) {
                if (is_array($head)) {
                    $this->headWriteMeta($post_id, $this->headMetaBefore($head['seo_before']));
                }
                $back = $this->opSave($post_id, $before, true);
                $restored = is_array($back) && $this->opSame($back, $before)
                    && (!is_array($head) || $this->headMetaIs($post_id, $this->headMetaBefore($head['seo_before'])));
                return $fail(['result' => 0, 'error' => 'save_changed_other', 'restored' => $restored ? 1 : 0]);
            }

            $record['s'] = 'done';
            $record['answer'] = [
                'result' => 1,
                'post_id' => $post_id,
                'before_sha256' => $current,
                'after_sha256' => $after,
                'modified_gmt' => $saved['post_modified_gmt'],
                'url' => get_permalink($post_id),
                'op' => 'done',
            ];
            if (is_array($head)) {
                $record['answer'] += $this->headDone($post_id);
            }
            $this->opWrite($key, $record);
            return $record['answer'];
        }

        /**
         * Webhook action "undo_patch": puts back the copy "before" of a done patch_post (undo_of = its key), byte for byte,
         * only while the post is exactly as that patch left it. No text from outside is taken. Run at most once per key
         * (op_key); a patch is undone once.
         * @param array<mixed> $data
         * @return array<string, mixed>
         */
        private function undoPatch($data)
        {
            $key = $this->opKey($data);
            $of = $this->opKey($data, 'undo_of');
            if (($key === '') || ($of === '') || ($key === $of)) {
                return ['result' => 0, 'error' => 'bad_key'];
            }
            $this->opCleanUp();
            $record = ['t' => time(), 's' => 'started', 'a' => 'undo_patch', 'since' => time(), 'undo_of' => $of, 'post_id' => 0] + (is_array($data['_edit_guard'] ?? null) ? $data['_edit_guard'] : []);
            if (!$this->opClaim($key, $record)) {
                $old = $this->opRead($key);
                return is_array($old) ? $this->opRepeat($old, 'undo_patch') : ['result' => 0, 'error' => 'op_store_failed'];
            }
            $fail = function ($answer) use ($key, &$record) {
                $record['s'] = 'failed';
                $record['answer'] = $answer;
                $this->opWrite($key, $record);
                return $answer;
            };

            $patch = $this->opRead($of);
            if (is_array($patch) && isset($patch['a']) && ($patch['a'] === 'patch_head')) {
                // the undo of an edit of the head alone: its own function, the rest of this one is for patch_post
                $answer = $this->undoHead($key, $of, $patch);
                $record['post_id'] = $this->opInt($patch, 'post_id');
                $record['s'] = ($this->opInt($answer, 'result') === 1) ? 'done' : 'failed';
                $record['answer'] = $answer;
                $this->opWrite($key, $record);
                return $answer;
            }
            if (!is_array($patch) || !isset($patch['a']) || ($patch['a'] !== 'patch_post')) {
                return $fail(['result' => 0, 'error' => 'op_not_found']);
            }
            $this->opTouch($of);
            if (isset($patch['s']) && ($patch['s'] === 'expired')) {
                return $fail(['result' => 0, 'error' => 'undo_expired']);
            }
            if (!isset($patch['s']) || ($patch['s'] !== 'done') || !isset($patch['undo']) || !is_array($patch['undo'])) {
                return $fail(['result' => 0, 'error' => 'op_not_done']);
            }
            if (!empty($patch['undone_by'])) {
                return $fail(['result' => 0, 'error' => 'already_undone', 'undone_by' => $this->opStr($patch, 'undone_by')]);
            }
            $post_id = $this->opInt($patch, 'post_id');
            $record['post_id'] = $post_id;
            $before = [
                'post_content' => (string)base64_decode($this->opStr($patch['undo'], 'content'), true),
                'post_title' => (string)base64_decode($this->opStr($patch['undo'], 'title'), true),
                'post_excerpt' => (string)base64_decode($this->opStr($patch['undo'], 'excerpt'), true),
            ];
            $before_sha = $this->opStr($patch, 'before_sha256');
            if (hash('sha256', $before['post_content']) !== $before_sha) {
                return $fail(['result' => 0, 'error' => 'op_broken']);
            }
            $row = $this->opPostRow($post_id);
            if (!is_array($row) || in_array($row['post_status'], ['trash', 'auto-draft', 'inherit'], true)) {
                return $fail(['result' => 0, 'error' => 'post_not_found']);
            }
            $current = hash('sha256', $row['post_content']);
            $done = function () use ($key, $of, $patch, $post_id, $before_sha, &$record) {
                $patch['undone_by'] = $key;
                $this->opWrite($of, $patch);
                $record['s'] = 'done';
                $record['answer'] = [
                    'result' => 1,
                    'post_id' => $post_id,
                    'after_sha256' => $before_sha,
                    'url' => get_permalink($post_id),
                    'op' => 'done',
                ];
                $this->opWrite($key, $record);
                return $record['answer'];
            };
            // a patch with a head: the title and the SEO meta it wrote go back too, only while they are what it wrote
            $head = (isset($patch['head']) && is_array($patch['head'])) ? $patch['head'] : null;
            $head_before = (is_array($head) && isset($patch['undo']['head']['seo_before']) && is_array($patch['undo']['head']['seo_before']))
                ? $this->headMetaBefore($patch['undo']['head']['seo_before']) : [];
            $head_after = (is_array($head) && isset($head['seo_after']) && is_array($head['seo_after'])) ? $head['seo_after'] : [];
            if (($current === $before_sha)
                && (!is_array($head) || (($row['post_title'] === $before['post_title']) && $this->headMetaIs($post_id, $head_before)))) {
                // already as before (put back by someone else): nothing to write
                return $done();
            }
            if (($current !== ($this->opStr($patch, 'after_sha256')))
                || ($row['post_title'] !== (is_array($head) ? $this->opStr($head, 'title') : $before['post_title']))
                || ($row['post_excerpt'] !== $before['post_excerpt'])
                || (is_array($head) && !$this->headMetaIs($post_id, $head_after))
            ) {
                return $fail(['result' => 0, 'error' => 'changed_since', 'current_sha256' => $current]);
            }
            if ($row['post_status'] !== 'publish') {
                return $fail(['result' => 0, 'error' => 'not_published']);
            }

            $this->opTimeLimit();
            if (is_array($head)) {
                $this->headWriteMeta($post_id, $head_before);
            }
            $saved = $this->opSave($post_id, $before, true);
            if (!is_array($saved) || !$this->opSame($saved, $before) || (is_array($head) && !$this->headMetaIs($post_id, $head_before))) {
                return $fail(['result' => 0, 'error' => 'save_changed_other', 'restored' => 0]);
            }
            return $done();
        }

        /**
         * Webhook action "get_op": the state of a key (none, started, done, failed, expired) and its answer. For a key that
         * started and never ended: the post with its mark (publish_once) or the sha256 of the post now (patch_post), so the
         * site can tell what happened without sending again.
         * @param array<mixed> $data
         * @return array<string, mixed>
         */
        private function getOp($data)
        {
            global $wpdb;
            $key = $this->opKey($data);
            if ($key === '') {
                return ['result' => 0, 'error' => 'bad_key'];
            }
            $this->opCleanUp();
            $record = $this->opRead($key);
            if (!is_array($record)) {
                return ['result' => 1, 'op' => ['state' => 'none']];
            }
            $this->opTouch($key);
            $op = [
                'state' => $this->opStr($record, 's'),
                'action' => $this->opStr($record, 'a'),
                'post_id' => $this->opInt($record, 'post_id'),
                'since' => $this->opInt($record, 'since'),
            ];
            foreach (['before_sha256', 'after_sha256', 'undo_of', 'undone_by', 'answer'] as $field) {
                if (isset($record[$field])) {
                    $op[$field] = $record[$field];
                }
            }
            if ($op['state'] === 'started') {
                if ($op['action'] === 'publish_once') {
                    $found = $wpdb->get_var($wpdb->prepare(
                        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s ORDER BY post_id LIMIT 1",
                        self::OP_POST_META,
                        $key
                    ));
                    $op['found_post_id'] = is_numeric($found) ? (int)$found : 0;
                    if ($op['found_post_id'] > 0) {
                        $p = get_post($op['found_post_id']);
                        $op['found_status'] = ($p instanceof WP_Post) ? $p->post_status : '';
                    }
                } elseif ($op['post_id'] > 0) {
                    $row = $this->opPostRow($op['post_id']);
                    $op['current_sha256'] = is_array($row) ? hash('sha256', $row['post_content']) : '';
                }
            }
            if ($op['state'] === 'done' && $op['action'] !== 'publish_once' && !isset($record['request_sha'])) {
                $op['manual_review'] = 1;
            }
            if ($op['state']==='done' && isset($record['original_head']) && !isset($record['request_sha'])) {
                $op['answer']=['result'=>0,'error'=>'edit_transaction_lost'];
            }
            return ['result' => 1, 'op' => $op];
        }

        /**
         * Elementor (1.17.0): get_elementor, patch_elementor, undo_elementor. A post made in Elementor
         * shows the tree of _elementor_data, not post_content, so the careful edit of patch_post cannot change it. These
         * actions work on the tree: the sha256 of the exact string of _elementor_data is the version, the edits name
         * elements by their ids. The keys live in the rows of the operations above (get_op answers them too), the copy
         * "before" holds both the tree and post_content. Nothing above is changed by them.
         */
        const EL_DATA_META = '_elementor_data';
        const EL_MAX_IDS = 20;
        const EL_MAX_BYTES = 2000000;
        const EL_CSS_CLASS = 'Elementor\\Core\\Files\\CSS\\Post';

        /**
         * The string of _elementor_data exactly as it is stored, read past every cache; null when the post has none
         * @param int $post_id
         * @return string|null
         */
        private function elData($post_id)
        {
            global $wpdb;
            $value = $wpdb->get_var($wpdb->prepare(
                "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1",
                $post_id,
                self::EL_DATA_META
            ));
            return is_string($value) ? $value : null;
        }

        /**
         * Elementor is there and has what a careful save needs: '' or elementor_off / elementor_old
         * @return string
         */
        private function elReady()
        {
            if (!class_exists('Elementor\\Plugin')) {
                return 'elementor_off';
            }
            $db = $this->elDb();
            if (!is_object($db) || !method_exists($db, 'save_plain_text') || !class_exists(self::EL_CSS_CLASS)) {
                return 'elementor_old';
            }
            return '';
        }

        /**
         * The database helper of Elementor (Plugin::$instance->db), null when there is none. The classes of Elementor are
         * named by strings: the plugin must load and pass its checks on sites without Elementor
         * @return object|null
         */
        private function elDb()
        {
            $class = 'Elementor\\Plugin';
            if (!class_exists($class) || !property_exists($class, 'instance')) {
                return null;
            }
            $instance = $class::$instance;
            if (!is_object($instance) || !isset($instance->db) || !is_object($instance->db)) {
                return null;
            }
            return $instance->db;
        }

        /**
         * A published post made in Elementor with its tree: [row, data, ''] or [null, '', error]
         * @param int $post_id
         * @return array{0: array<string, string>|null, 1: string, 2: string}
         */
        private function elPost($post_id)
        {
            $row = ($post_id > 0) ? $this->opPostRow($post_id) : null;
            if (!is_array($row) || !in_array($row['post_type'], $this->getPostTypes(), true)) {
                return [null, '', 'post_not_found'];
            }
            if ($row['post_status'] !== 'publish') {
                return [null, '', 'not_published'];
            }
            if ($row['post_password'] !== '') {
                return [null, '', 'password'];
            }
            if (get_post_meta($post_id, '_elementor_edit_mode', true) !== 'builder') {
                return [null, '', 'not_elementor'];
            }
            $data = $this->elData($post_id);
            if (!is_string($data) || ($data === '')) {
                return [null, '', 'not_elementor'];
            }
            if (strlen($data) + strlen($row['post_content']) > self::OP_MAX_CONTENT) {
                return [null, '', 'too_large'];
            }
            return [$row, $data, ''];
        }

        /**
         * Webhook action "get_elementor": the tree of posts made in Elementor, exactly as stored (post_ids = "12,15", at most
         * 20). Read only. A post that is not published, has a password or is not an Elementor post comes with its error;
         * when the answer would pass 2 MB the rest comes with the error "later" (ask again).
         * @param array<mixed> $data
         * @return array<string, mixed>
         */
        private function getElementor($data)
        {
            $list = $this->changesParam($data, 'post_ids');
            if (!preg_match('/^[1-9][0-9]{0,19}(,[1-9][0-9]{0,19})*$/', $list)) {
                return ['result' => 0, 'error' => 'bad_request'];
            }
            $ids = array_values(array_unique(array_map('intval', explode(',', $list))));
            if (count($ids) > self::EL_MAX_IDS) {
                return ['result' => 0, 'error' => 'bad_request'];
            }
            $ready = $this->elReady();
            $posts = [];
            $bytes = 0;
            foreach ($ids as $id) {
                if ($ready === 'elementor_off') {
                    $posts[] = ['post_id' => $id, 'error' => 'elementor_off'];
                    continue;
                }
                list($row, $tree, $error) = $this->elPost($id);
                if (!is_array($row)) {
                    $posts[] = ['post_id' => $id, 'error' => $error];
                    continue;
                }
                if (($bytes > 0) && ($bytes + strlen($tree) > self::EL_MAX_BYTES)) {
                    $posts[] = ['post_id' => $id, 'error' => 'later'];
                    continue;
                }
                $bytes += strlen($tree);
                $posts[] = [
                    'post_id' => $id,
                    'data' => $tree,
                    'data_sha256' => hash('sha256', $tree),
                    'content_sha256' => hash('sha256', $row['post_content']),
                    'modified_gmt' => $row['post_modified_gmt'],
                ];
            }
            return [
                'result' => 1,
                'elementor' => defined('ELEMENTOR_VERSION') ? (string)constant('ELEMENTOR_VERSION') : '',
                'posts' => $posts,
            ];
        }

        /**
         * Every element of a tree by id: id => [the element, count]
         * @param mixed $list
         * @param array<string, array{0: array<mixed>, 1: int}> $map
         * @return void
         */
        private function elIndex($list, &$map)
        {
            if (!is_array($list)) {
                return;
            }
            foreach ($list as $el) {
                if (!is_array($el)) {
                    continue;
                }
                $id = (isset($el['id']) && is_string($el['id'])) ? $el['id'] : '';
                if ($id !== '') {
                    $map[$id] = [$el, isset($map[$id]) ? $map[$id][1] + 1 : 1];
                }
                if (isset($el['elements'])) {
                    $this->elIndex($el['elements'], $map);
                }
            }
        }

        /**
         * Settings of a widget without its text: what makes its look, in a stable form
         * @param mixed $settings
         * @param string $type
         * @return string
         */
        private function elLook($settings, $type)
        {
            if (!is_array($settings)) {
                return '[]';
            }
            unset($settings['title'], $settings['header_size'], $settings['editor']);
            $sort = function ($a) use (&$sort) {
                if (is_array($a)) {
                    ksort($a);
                    foreach ($a as $k => $v) {
                        $a[$k] = $sort($v);
                    }
                }
                return $a;
            };
            $json = wp_json_encode($sort($settings));
            return is_string($json) ? $json : '';
        }

        /**
         * A new element of a patch: a heading or a text widget with an id the tree does not have, its text clean, its look
         * none or the look of a widget of the same kind in this post. '' or the reason
         * @param mixed $el
         * @param array<string, array{0: array<mixed>, 1: int}> $map
         * @param array<string, bool> $looks "type look" of the widgets of the post
         * @return string
         */
        private function elNewWidget($el, $map, $looks)
        {
            if (!is_array($el)) {
                return 'not_element';
            }
            $keys = array_keys($el);
            sort($keys);
            if (($keys !== ['elType', 'elements', 'id', 'settings', 'widgetType']) && ($keys !== ['elType', 'elements', 'id', 'isInner', 'settings', 'widgetType'])) {
                return 'fields';
            }
            $id = is_string($el['id']) ? $el['id'] : '';
            if (!preg_match('/^[0-9a-f]{7}$/', $id) || isset($map[$id])) {
                return 'id';
            }
            if (($el['elType'] !== 'widget') || ($el['elements'] !== []) || (isset($el['isInner']) && !is_bool($el['isInner'])) || !is_array($el['settings'])) {
                return 'fields';
            }
            $type = is_string($el['widgetType']) ? $el['widgetType'] : '';
            $s = $el['settings'];
            if ($type === 'heading') {
                $title = (isset($s['title']) && is_string($s['title'])) ? $s['title'] : '';
                $size = (isset($s['header_size']) && is_string($s['header_size'])) ? $s['header_size'] : '';
                if (($title === '') || !in_array($size, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true) || isset($s['editor'])) {
                    return 'heading';
                }
                if (!$this->patchPieceClean($title) || (strpos($title, '<img') !== false)) {
                    return 'piece_cleaned';
                }
            } elseif ($type === 'text-editor') {
                $text = (isset($s['editor']) && is_string($s['editor'])) ? $s['editor'] : '';
                if (($text === '') || (strlen($text) > self::OP_MAX_PIECE) || !preg_match('//u', $text) || isset($s['title']) || isset($s['header_size'])) {
                    return 'text';
                }
                if (!$this->patchPieceClean($text)) {
                    return 'piece_cleaned';
                }
                if (!$this->patchImagesLocal($text)) {
                    return 'foreign_image';
                }
            } else {
                return 'type';
            }
            $look = $this->elLook($s, $type);
            if (($look !== '[]') && !isset($looks[$type . ' ' . $look])) {
                return 'look';
            }
            return '';
        }

        /**
         * Puts $put in place of the siblings $ids (or right after the element $ids[0] when $after), wherever they stand
         * @param array<mixed> $list
         * @param array<int, string> $ids
         * @param array<int, mixed> $put
         * @param bool $after
         * @return array{0: array<mixed>, 1: int} the new list, 1 - done, 0 - not found, -1 - the ids are not siblings in order
         */
        private function elSplice($list, $ids, $put, $after)
        {
            $n = count($list);
            for ($i = 0; $i < $n; $i++) {
                $el = isset($list[$i]) ? $list[$i] : null;
                if (!is_array($el)) {
                    continue;
                }
                if (isset($el['id']) && ($el['id'] === $ids[0])) {
                    for ($k = 1; $k < count($ids); $k++) {
                        $next = isset($list[$i + $k]) ? $list[$i + $k] : null;
                        if (!is_array($next) || !isset($next['id']) || ($next['id'] !== $ids[$k])) {
                            return [$list, -1];
                        }
                    }
                    array_splice($list, $after ? $i + 1 : $i, $after ? 0 : count($ids), $put);
                    return [$list, 1];
                }
                if (isset($el['elements']) && is_array($el['elements']) && (array_values($el['elements']) === $el['elements'])) {
                    list($sub, $found) = $this->elSplice($el['elements'], $ids, $put, $after);
                    if ($found !== 0) {
                        $el['elements'] = $sub;
                        $list[$i] = $el;
                        return [$list, $found];
                    }
                }
            }
            return [$list, 0];
        }

        /**
         * Sets the HTML of the text widget $id
         * @param array<mixed> $list
         * @param string $id
         * @param string $html
         * @return array{0: array<mixed>, 1: bool}
         */
        private function elSetText($list, $id, $html)
        {
            foreach ($list as $i => $el) {
                if (!is_array($el)) {
                    continue;
                }
                if (isset($el['id']) && ($el['id'] === $id)) {
                    $el['settings']['editor'] = $html;
                    $list[$i] = $el;
                    return [$list, true];
                }
                if (isset($el['elements']) && is_array($el['elements'])) {
                    list($sub, $found) = $this->elSetText($el['elements'], $id, $html);
                    if ($found) {
                        $el['elements'] = $sub;
                        $list[$i] = $el;
                        return [$list, true];
                    }
                }
            }
            return [$list, false];
        }

        /**
         * The operations of a patch applied to the tree. Each names elements of the tree as it is now:
         *   {"op":"replace","ids":[...],"put":[...]} - siblings in order are replaced by the elements of put;
         *   {"op":"after","id":"...","put":[...]} - the elements of put go right after the element;
         *   {"op":"html","id":"...","base_sha256":"...","edits":[{at,cut,put}]} - edits of the HTML of one text widget,
         *   as patch_post does them on post_content.
         * An element of put is either one of the elements this "replace" takes away, exactly as it is (kept), or a new
         * heading or text widget (elNewWidget()). An element is touched by one operation at most.
         * Returns [the new tree, '', ''] or [[], error, detail]
         * @param string $json
         * @param array<mixed> $tree
         * @return array{0: array<mixed>, 1: string, 2: string}
         */
        private function elApply($json, $tree)
        {
            $ops = json_decode($json, true);
            if (!is_array($ops) || (count($ops) === 0) || (count($ops) > self::OP_MAX_EDITS) || (array_keys($ops) !== range(0, count($ops) - 1))) {
                return [[], 'bad_ops', 'list'];
            }
            $map = [];
            $this->elIndex($tree, $map);
            $looks = [];
            foreach ($map as $item) {
                $el = $item[0];
                if (isset($el['widgetType']) && is_string($el['widgetType']) && in_array($el['widgetType'], ['heading', 'text-editor'], true)) {
                    $looks[$el['widgetType'] . ' ' . $this->elLook(isset($el['settings']) ? $el['settings'] : [], $el['widgetType'])] = true;
                }
            }
            $touched = [];
            $new_ids = [];
            foreach ($ops as $n => $op) {
                $kind = is_array($op) && isset($op['op']) && is_string($op['op']) ? $op['op'] : '';
                if ($kind === 'html') {
                    $id = (isset($op['id']) && is_string($op['id'])) ? $op['id'] : '';
                    $base = (isset($op['base_sha256']) && is_string($op['base_sha256'])) ? $op['base_sha256'] : '';
                    if (!isset($map[$id]) || ($map[$id][1] !== 1) || isset($touched[$id]) || !isset($op['edits']) || !is_array($op['edits'])) {
                        return [[], 'bad_ops', 'op ' . $n];
                    }
                    $el = $map[$id][0];
                    $html = (isset($el['widgetType'], $el['settings']['editor']) && ($el['widgetType'] === 'text-editor') && is_string($el['settings']['editor']))
                        ? $el['settings']['editor'] : null;
                    if (!is_string($html)) {
                        return [[], 'bad_ops', 'op ' . $n . ' not a text widget'];
                    }
                    if (hash('sha256', $html) !== $base) {
                        return [[], 'version_mismatch', 'op ' . $n];
                    }
                    $edits_json = wp_json_encode($op['edits']);
                    list($edits, $error, $index) = $this->patchEdits(is_string($edits_json) ? $edits_json : '', $html);
                    if ($error !== '') {
                        return [[], 'bad_ops', 'op ' . $n . ' edit ' . $index];
                    }
                    foreach ($edits as $e) {
                        if (!$this->patchPieceClean($e['put'])) {
                            return [[], 'piece_cleaned', 'op ' . $n . ' edit ' . $e['i']];
                        }
                        if (!$this->patchImagesLocal($e['put'])) {
                            return [[], 'foreign_image', 'op ' . $n . ' edit ' . $e['i']];
                        }
                        $html = substr($html, 0, $e['at']) . $e['put'] . substr($html, $e['at'] + $e['cut']);
                    }
                    list($tree, $found) = $this->elSetText($tree, $id, $html);
                    if (!$found) {
                        return [[], 'bad_ops', 'op ' . $n];
                    }
                    $touched[$id] = true;
                    continue;
                }
                if ((($kind !== 'replace') && ($kind !== 'after')) || !isset($op['put']) || !is_array($op['put'])
                    || (count($op['put']) === 0) || (array_keys($op['put']) !== range(0, count($op['put']) - 1))
                ) {
                    return [[], 'bad_ops', 'op ' . $n];
                }
                $given = [];
                if ($kind === 'replace') {
                    $given = (isset($op['ids']) && is_array($op['ids'])) ? array_values($op['ids']) : [];
                } elseif (isset($op['id'])) {
                    $given = [$op['id']];
                }
                if ((count($given) === 0) || (count($given) > 500)) {
                    return [[], 'bad_ops', 'op ' . $n];
                }
                $ids = [];
                $taken = [];
                foreach ($given as $id) {
                    if (!is_string($id) || !isset($map[$id]) || ($map[$id][1] !== 1) || isset($touched[$id]) || isset($taken[$id])) {
                        return [[], 'bad_ops', 'op ' . $n . ' id'];
                    }
                    $ids[] = $id;
                    $taken[$id] = $map[$id][0];
                }
                $put = array_values($op['put']);
                foreach ($put as $k => $el) {
                    $pid = (is_array($el) && isset($el['id']) && is_string($el['id'])) ? $el['id'] : '';
                    if (($kind === 'replace') && isset($taken[$pid])) {
                        // an element this replace takes away, put back exactly as it was
                        if ($el !== $taken[$pid]) {
                            return [[], 'bad_piece', 'op ' . $n . ' put ' . $k . ' kept element changed'];
                        }
                        unset($taken[$pid]);
                        $touched[$pid] = true;
                        continue;
                    }
                    $why = isset($new_ids[$pid]) ? 'id' : $this->elNewWidget($el, $map, $looks);
                    if ($why !== '') {
                        $error = in_array($why, ['piece_cleaned', 'foreign_image'], true) ? $why : 'bad_piece';
                        return [[], $error, 'op ' . $n . ' put ' . $k . ' ' . $why];
                    }
                    $new_ids[$pid] = true;
                }
                foreach ($ids as $id) {
                    $touched[$id] = true;
                }
                list($tree, $found) = $this->elSplice($tree, $ids, $put, $kind === 'after');
                if ($found !== 1) {
                    return [[], 'bad_ops', 'op ' . $n . (($found < 0) ? ' not siblings' : ' not found')];
                }
            }
            return [$tree, '', ''];
        }

        /**
         * Writes the tree as the editor of Elementor saves it for an administrator (the string as it is, then
         * DB::save_plain_text() for post_content), with the cleaning filters of WordPress off for the save of post_content
         * (as patch_post: without a logged-in user WordPress would clean the whole text), then drops what Elementor keeps
         * of the old tree: the CSS of the post, the cache of its elements and the list of its assets (each is made again
         * at the next view). $content: a post_content to put back byte for byte (the restore), null - Elementor makes it.
         * @param int $post_id
         * @param string $tree
         * @param string|null $content
         * @return void
         */
        private function elWrite($post_id, $tree, $content)
        {
            global $wpdb;
            // straight into the row, as the string is: update_metadata() would pass it through the sanitize callback Elementor
            // registers for _elementor_data (Elementor 4: wp_kses over the whole tree and a new JSON string when the user
            // lacks unfiltered_html, and a webhook has no user), which changes the parts of the tree we did not touch. The new
            // pieces were checked by the cleaning of update_post first (elApply()), as patch_post does it
            $written = $wpdb->update($wpdb->postmeta, ['meta_value' => $tree], ['post_id' => $post_id, 'meta_key' => self::EL_DATA_META]);
            wp_cache_delete($post_id, 'post_meta');
            if ($written === false) {
                throw new \RuntimeException('meta_not_written');
            }
            if (is_null($content)) {
                $db = $this->elDb();
                if (!is_object($db) || !method_exists($db, 'save_plain_text')) {
                    throw new \RuntimeException('elementor_old');
                }
                $this->withRawSave(function () use ($db, $post_id) {
                    $db->save_plain_text($post_id);
                    return true;
                });
            } else {
                $row = $this->opPostRow($post_id);
                if (is_array($row)) {
                    $this->opSave($post_id, ['post_content' => $content, 'post_title' => $row['post_title'], 'post_excerpt' => $row['post_excerpt']], true);
                }
            }
            try {
                $create = [self::EL_CSS_CLASS, 'create'];
                $css = is_callable($create) ? call_user_func($create, $post_id) : null;
                if (is_object($css) && method_exists($css, 'delete')) {
                    $css->delete();
                }
            } catch (\Throwable $e) {
                delete_post_meta($post_id, '_elementor_css');
            }
            delete_post_meta($post_id, '_elementor_element_cache');
            delete_post_meta($post_id, '_elementor_page_assets');
            clean_post_cache($post_id);
        }

        /**
         * Webhook action "patch_elementor": changes only the named elements of the tree of a published Elementor post,
         * when the tree is still the version the operations were made for (base_sha256 = sha256 of the string of
         * _elementor_data). The copy "before" (the tree and post_content) goes into the row of the key first. After the save
         * the stored tree must be exactly the new one, and the title, excerpt and status the same; otherwise the copy
         * "before" is put back and the answer is save_changed_other.
         * @param array<mixed> $data
         * @return array<string, mixed>
         */
        private function patchElementor($data)
        {
            $key = $this->opKey($data);
            if ($key === '') {
                return ['result' => 0, 'error' => 'bad_key'];
            }
            $this->opCleanUp();
            $post_id = (isset($data['post_id']) && is_numeric($data['post_id'])) ? (int)$data['post_id'] : 0;
            $record = ['t' => time(), 's' => 'started', 'a' => 'patch_elementor', 'since' => time(), 'post_id' => $post_id] + (is_array($data['_edit_guard'] ?? null) ? $data['_edit_guard'] : []);
            if (!$this->opClaim($key, $record)) {
                $old = $this->opRead($key);
                return is_array($old) ? $this->opRepeat($old, 'patch_elementor') : ['result' => 0, 'error' => 'op_store_failed'];
            }
            $fail = function ($answer) use ($key, &$record) {
                $record['s'] = 'failed';
                $record['answer'] = $answer;
                if (!isset($answer['restored']) || ($answer['restored'] === 1)) {
                    unset($record['undo']);
                }
                $this->opWrite($key, $record);
                return $answer;
            };

            $base = strtolower($this->changesParam($data, 'base_sha256'));
            $json = (isset($data['ops_json']) && is_string($data['ops_json'])) ? $data['ops_json'] : '';
            if (!preg_match('/^[0-9a-f]{64}$/', $base) || ($json === '')) {
                return $fail(['result' => 0, 'error' => 'bad_request']);
            }
            $ready = $this->elReady();
            if ($ready !== '') {
                return $fail(['result' => 0, 'error' => $ready]);
            }
            list($row, $tree_raw, $error) = $this->elPost($post_id);
            if (!is_array($row)) {
                return $fail(['result' => 0, 'error' => $error]);
            }
            $current = hash('sha256', $tree_raw);
            if ($current !== $base) {
                return $fail(['result' => 0, 'error' => 'version_mismatch', 'current_sha256' => $current]);
            }
            $tree = json_decode($tree_raw, true);
            if (!is_array($tree) || (array_values($tree) !== $tree)) {
                return $fail(['result' => 0, 'error' => 'bad_ops', 'detail' => 'tree']);
            }
            list($new_tree, $error, $detail) = $this->elApply($json, $tree);
            if ($error !== '') {
                return $fail(['result' => 0, 'error' => $error, 'detail' => $detail]);
            }
            $new = wp_json_encode($new_tree);
            if (!is_string($new) || ($new === '')) {
                return $fail(['result' => 0, 'error' => 'bad_ops', 'detail' => 'encode']);
            }
            if (($new_tree === $tree) || ($new === $tree_raw)) {
                return $fail(['result' => 0, 'error' => 'bad_ops', 'detail' => 'no_change']);
            }
            // the head (title, SEO title, description): only when head_json is given
            $head = null;
            if (isset($data['head_json'])) {
                list($head, $error, $head_now) = $this->headPlan($data['head_json'], $post_id, $row);
                if (!is_array($head)) {
                    return $fail(($head_now !== '') ? ['result' => 0, 'error' => $error, 'current_head_sha256' => $head_now] : ['result' => 0, 'error' => $error]);
                }
            }

            $content = $row['post_content'];
            $after = hash('sha256', $new);
            if (isset($data['expected_after']) && $data['expected_after'] !== $after) {
                return $fail(['result'=>0,'error'=>'unexpected_result']);
            }
            $record['before_sha256'] = $current;
            $record['after_sha256'] = $after;
            $record['content_before_sha256'] = hash('sha256', $content);
            $record['undo'] = ['data' => base64_encode($tree_raw), 'content' => base64_encode($content)];
            if (is_array($head)) {
                $record['undo']['head'] = ['title' => base64_encode($row['post_title']), 'seo_before' => $head['seo_before']];
                $record['head'] = ['seo' => $head['seo'], 'title' => $head['title'], 'seo_after' => $head['seo_after']];
            }
            if (!$this->opWrite($key, $record)) {
                return $fail(['result' => 0, 'error' => 'op_store_failed']);
            }

            $this->opTimeLimit();
            $broke = '';
            try {
                if (is_array($head)) {
                    $this->headWriteMeta($post_id, $head['seo_after']);
                }
                $this->elWrite($post_id, $new, null);
                if (is_array($head) && ($head['title'] !== $row['post_title'])) {
                    $this->headSetTitle($post_id, $head['title']);
                }
            } catch (\Throwable $e) {
                $broke = 'exception';
            }
            $saved = $this->opPostRow($post_id);
            $stored = $this->elData($post_id);
            $same = ($broke === '') && is_array($saved) && ($stored === $new) && ($saved['post_status'] === 'publish')
                && ($saved['post_title'] === (is_array($head) ? $head['title'] : $row['post_title'])) && ($saved['post_excerpt'] === $row['post_excerpt'])
                && (get_post_meta($post_id, '_elementor_edit_mode', true) === 'builder')
                && (!is_array($head) || $this->headMetaIs($post_id, $head['seo_after']));
            if (!$same) {
                if (is_array($head)) {
                    try {
                        $this->headWriteMeta($post_id, $this->headMetaBefore($head['seo_before']));
                        $this->headSetTitle($post_id, $row['post_title']);
                    } catch (\Throwable $e) {
                        // the check below tells
                    }
                }
                try {
                    $this->elWrite($post_id, $tree_raw, $content);
                } catch (\Throwable $e) {
                    // the check below tells
                }
                $back = $this->opPostRow($post_id);
                $restored = is_array($back) && ($back['post_content'] === $content) && ($this->elData($post_id) === $tree_raw)
                    && (!is_array($head) || (($back['post_title'] === $row['post_title']) && $this->headMetaIs($post_id, $this->headMetaBefore($head['seo_before']))));
                return $fail(['result' => 0, 'error' => 'save_changed_other', 'restored' => $restored ? 1 : 0]);
            }

            $record['content_after_sha256'] = hash('sha256', $saved['post_content']);
            $record['s'] = 'done';
            $record['answer'] = [
                'result' => 1,
                'post_id' => $post_id,
                'before_sha256' => $current,
                'after_sha256' => $after,
                'content_after_sha256' => $record['content_after_sha256'],
                'modified_gmt' => $saved['post_modified_gmt'],
                'url' => get_permalink($post_id),
                'op' => 'done',
            ];
            if (is_array($head)) {
                $record['answer'] += $this->headDone($post_id);
            }
            $this->opWrite($key, $record);
            return $record['answer'];
        }

        /**
         * Webhook action "undo_elementor": puts back the copy "before" of a done patch_elementor (undo_of = its key): the
         * tree and post_content byte for byte, only while the post is exactly as that patch left it (its tree and its
         * post_content). No text from outside is taken. Run at most once per key; a patch is undone once.
         * @param array<mixed> $data
         * @return array<string, mixed>
         */
        private function undoElementor($data)
        {
            $key = $this->opKey($data);
            $of = $this->opKey($data, 'undo_of');
            if (($key === '') || ($of === '') || ($key === $of)) {
                return ['result' => 0, 'error' => 'bad_key'];
            }
            $this->opCleanUp();
            $record = ['t' => time(), 's' => 'started', 'a' => 'undo_elementor', 'since' => time(), 'undo_of' => $of, 'post_id' => 0] + (is_array($data['_edit_guard'] ?? null) ? $data['_edit_guard'] : []);
            if (!$this->opClaim($key, $record)) {
                $old = $this->opRead($key);
                return is_array($old) ? $this->opRepeat($old, 'undo_elementor') : ['result' => 0, 'error' => 'op_store_failed'];
            }
            $fail = function ($answer) use ($key, &$record) {
                $record['s'] = 'failed';
                $record['answer'] = $answer;
                $this->opWrite($key, $record);
                return $answer;
            };

            $patch = $this->opRead($of);
            if (!is_array($patch) || !isset($patch['a']) || ($patch['a'] !== 'patch_elementor')) {
                return $fail(['result' => 0, 'error' => 'op_not_found']);
            }
            $this->opTouch($of);
            if (isset($patch['s']) && ($patch['s'] === 'expired')) {
                return $fail(['result' => 0, 'error' => 'undo_expired']);
            }
            if (!isset($patch['s']) || ($patch['s'] !== 'done') || !isset($patch['undo']) || !is_array($patch['undo'])) {
                return $fail(['result' => 0, 'error' => 'op_not_done']);
            }
            if (!empty($patch['undone_by'])) {
                return $fail(['result' => 0, 'error' => 'already_undone', 'undone_by' => $this->opStr($patch, 'undone_by')]);
            }
            $post_id = $this->opInt($patch, 'post_id');
            $record['post_id'] = $post_id;
            $tree = (string)base64_decode($this->opStr($patch['undo'], 'data'), true);
            $content = (string)base64_decode($this->opStr($patch['undo'], 'content'), true);
            $before_sha = $this->opStr($patch, 'before_sha256');
            if ((hash('sha256', $tree) !== $before_sha) || (hash('sha256', $content) !== $this->opStr($patch, 'content_before_sha256'))) {
                return $fail(['result' => 0, 'error' => 'op_broken']);
            }
            $ready = $this->elReady();
            if ($ready !== '') {
                return $fail(['result' => 0, 'error' => $ready]);
            }
            $row = $this->opPostRow($post_id);
            if (!is_array($row) || in_array($row['post_status'], ['trash', 'auto-draft', 'inherit'], true)) {
                return $fail(['result' => 0, 'error' => 'post_not_found']);
            }
            $stored = $this->elData($post_id);
            $current = is_string($stored) ? hash('sha256', $stored) : '';
            $done = function () use ($key, $of, $patch, $post_id, $before_sha, &$record) {
                $patch['undone_by'] = $key;
                $this->opWrite($of, $patch);
                $record['s'] = 'done';
                $record['answer'] = [
                    'result' => 1,
                    'post_id' => $post_id,
                    'after_sha256' => $before_sha,
                    'url' => get_permalink($post_id),
                    'op' => 'done',
                ];
                $this->opWrite($key, $record);
                return $record['answer'];
            };
            // a patch with a head: the title and the SEO meta it wrote go back too, only while they are what it wrote
            $head = (isset($patch['head']) && is_array($patch['head'])) ? $patch['head'] : null;
            $title_before = (is_array($head) && isset($patch['undo']['head']) && is_array($patch['undo']['head']))
                ? (string)base64_decode($this->opStr($patch['undo']['head'], 'title'), true) : '';
            $head_before = (is_array($head) && isset($patch['undo']['head']['seo_before']) && is_array($patch['undo']['head']['seo_before']))
                ? $this->headMetaBefore($patch['undo']['head']['seo_before']) : [];
            $head_after = (is_array($head) && isset($head['seo_after']) && is_array($head['seo_after'])) ? $head['seo_after'] : [];
            if (($current === $before_sha) && ($row['post_content'] === $content)
                && (!is_array($head) || (($row['post_title'] === $title_before) && $this->headMetaIs($post_id, $head_before)))) {
                // already as before (put back by someone else): nothing to write
                return $done();
            }
            if (($current !== $this->opStr($patch, 'after_sha256'))
                || (hash('sha256', $row['post_content']) !== $this->opStr($patch, 'content_after_sha256'))
                || (get_post_meta($post_id, '_elementor_edit_mode', true) !== 'builder')
                || (is_array($head) && (($row['post_title'] !== $this->opStr($head, 'title')) || !$this->headMetaIs($post_id, $head_after)))
            ) {
                return $fail(['result' => 0, 'error' => 'changed_since', 'current_sha256' => $current]);
            }
            if ($row['post_status'] !== 'publish') {
                return $fail(['result' => 0, 'error' => 'not_published']);
            }

            $this->opTimeLimit();
            try {
                if (is_array($head)) {
                    // the title first: elWrite() puts post_content back with the title the post has then
                    $this->headWriteMeta($post_id, $head_before);
                    $this->headSetTitle($post_id, $title_before);
                }
                $this->elWrite($post_id, $tree, $content);
            } catch (\Throwable $e) {
                // the check below tells
            }
            $back = $this->opPostRow($post_id);
            if (!is_array($back) || ($back['post_content'] !== $content) || ($this->elData($post_id) !== $tree)
                || (is_array($head) && (($back['post_title'] !== $title_before) || !$this->headMetaIs($post_id, $head_before)))) {
                return $fail(['result' => 0, 'error' => 'save_changed_other', 'restored' => 0]);
            }
            return $done();
        }

        /**
         * The head of a post (1.17.0): the title of
         * the post and, for the one SEO plugin that keeps them, its SEO title and meta description. Only Yoast SEO and Rank Math
         * are known here; with neither of them, or with both active, the plugin does not know where the description lives and
         * says so (seo ''). The old actions (post, update_post) keep writing the SEO fields their own way (PostMeta).
         */
        const HEAD_SEO = [
            'yoast' => [['wordpress-seo/wp-seo.php', 'wordpress-seo-premium/wp-seo-premium.php'], '_yoast_wpseo_title', '_yoast_wpseo_metadesc'],
            'rank_math' => [['seo-by-rank-math/rank-math.php'], 'rank_math_title', 'rank_math_description'],
        ];
        const HEAD_TITLE_MAX = 600; // bytes of a new title at most
        const HEAD_SEO_MAX = 1000; // bytes of a new SEO title or description at most

        /**
         * The known SEO plugins that are active: [the one that keeps the head ('' - none or more than one), all active]
         * @return array{0: string, 1: list<string>}
         */
        private function headSeoPlugin()
        {
            if (!function_exists('is_plugin_active')) {
                include_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $active = [];
            foreach (self::HEAD_SEO as $name => $plugin) {
                foreach ($plugin[0] as $file) {
                    if (is_plugin_active($file)) {
                        $active[] = $name;
                        break;
                    }
                }
            }
            return [(count($active) === 1) ? $active[0] : '', $active];
        }

        /**
         * The meta keys of the SEO title and the description of an SEO plugin: [title key, description key]
         * @param string $seo
         * @return array{0: string, 1: string}
         */
        private function headKeys($seo)
        {
            return isset(self::HEAD_SEO[$seo]) ? [self::HEAD_SEO[$seo][1], self::HEAD_SEO[$seo][2]] : ['', ''];
        }

        /**
         * One meta value of a post as it is stored now ('' when there is none), read past the cache
         * @param int $post_id
         * @param string $key
         * @return string
         */
        private function headMeta($post_id, $key)
        {
            wp_cache_delete($post_id, 'post_meta');
            $v = get_post_meta($post_id, $key, true);
            return is_scalar($v) ? (string)$v : '';
        }

        /**
         * The head of a post now
         * @param int $post_id
         * @param array<string, string> $row opPostRow()
         * @return array{title: string, seo: string, seo_plugins: list<string>, seo_title: string, seo_description: string}
         */
        private function headRead($post_id, $row)
        {
            list($seo, $active) = $this->headSeoPlugin();
            list($kt, $kd) = $this->headKeys($seo);
            return [
                'title' => $row['post_title'],
                'seo' => $seo,
                'seo_plugins' => $active,
                'seo_title' => ($seo === '') ? '' : $this->headMeta($post_id, $kt),
                'seo_description' => ($seo === '') ? '' : $this->headMeta($post_id, $kd),
            ];
        }

        /**
         * The fingerprint of a head: the site sends it back with head_json, the edit goes only while the head is still this one
         * @param array{title: string, seo: string, seo_title: string, seo_description: string} $head
         * @return string
         */
        private function headSha($head)
        {
            return hash('sha256', (string)wp_json_encode([$head['title'], $head['seo'], $head['seo_title'], $head['seo_description']],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        /**
         * Webhook action "get_head": the title of a post, the SEO plugin that keeps its SEO title and description (seo '' -
         * not known: none of Yoast SEO and Rank Math, or both; seo_plugins says which are active), those two values ('' -
         * not set: the plugin makes them from its template) and head_sha256 for head_json. Read only.
         * @param array<mixed> $data
         * @return array<string, mixed>
         */
        private function getHead($data)
        {
            $post_id = (isset($data['post_id']) && is_numeric($data['post_id'])) ? (int)$data['post_id'] : 0;
            $row = ($post_id > 0) ? $this->opPostRow($post_id) : null;
            if (!is_array($row) || !in_array($row['post_type'], $this->getPostTypes(), true)
                || in_array($row['post_status'], ['trash', 'auto-draft', 'inherit'], true)) {
                return ['result' => 0, 'error' => 'post_not_found'];
            }
            $head = $this->headRead($post_id, $row);
            return [
                'result' => 1,
                'post_id' => $post_id,
                'post_status' => $row['post_status'],
                'title' => $head['title'],
                'seo' => $head['seo'],
                'seo_plugins' => $head['seo_plugins'],
                'seo_title' => $head['seo_title'],
                'seo_description' => $head['seo_description'],
                'head_sha256' => $this->headSha($head),
                // this plugin has the action patch_head (the head alone, without a change of the text)
                'head_only' => 1,
                'safe_actions' => 1,
                'safe_protocol' => 2,
                'safe_link' => 1,
                'safe_patch' => $this->canLockEdit() && $row['post_status'] === 'publish' && $row['post_password'] === '' ? 1 : 0,
                'body_sha256' => hash('sha256', $this->headText($post_id, $row)),
            ];
        }

        /**
         * Is a new value of the head plain text the site may write? One line, no tags, no spaces at the ends, not empty
         * @param mixed $value
         * @param int $max bytes
         * @return bool
         */
        private function headTextOk($value, $max)
        {
            return is_string($value) && ($value !== '') && (strlen($value) <= $max) && (trim($value) === $value)
                && !preg_match('/[<>\x00-\x1F\x7F]/', $value) && (preg_match('//u', $value) === 1);
        }

        /**
         * The field head_json of patch_post / patch_elementor: {"was_sha256": <head_sha256 of get_head>, "title": <new title>
         * or null, "seo_title": <new SEO title> or null, "seo_description": <new description> or null}; null - keep.
         * [plan, '', ''] or [null, error, the head_sha256 of now when it differs]
         * @param mixed $json
         * @param int $post_id
         * @param array<string, string> $row opPostRow()
         * @return array{0: array{seo: string, title: string, seo_after: array<string, string>, seo_before: array<string, array{e: int, v: string}>}|null, 1: string, 2: string}
         */
        private function headPlan($json, $post_id, $row)
        {
            $plan = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($plan) || !isset($plan['was_sha256']) || !is_string($plan['was_sha256']) || !preg_match('/^[0-9a-f]{64}$/', $plan['was_sha256'])) {
                return [null, 'bad_head', ''];
            }
            $now = $this->headRead($post_id, $row);
            $sha = $this->headSha($now);
            if ($sha !== $plan['was_sha256']) {
                return [null, 'head_mismatch', $sha];
            }
            $title = isset($plan['title']) ? $plan['title'] : null;
            if (!is_null($title) && !$this->headTextOk($title, self::HEAD_TITLE_MAX)) {
                return [null, 'bad_head', ''];
            }
            $seo_after = [];
            $seo_before = [];
            list($kt, $kd) = $this->headKeys($now['seo']);
            foreach (['seo_title' => $kt, 'seo_description' => $kd] as $field => $key) {
                $value = isset($plan[$field]) ? $plan[$field] : null;
                if (is_null($value)) {
                    continue;
                }
                if ($now['seo'] === '') {
                    return [null, 'no_seo_plugin', ''];
                }
                if (!$this->headTextOk($value, self::HEAD_SEO_MAX)) {
                    return [null, 'bad_head', ''];
                }
                $seo_after[$key] = is_string($value) ? $value : '';
                $seo_before[$key] = ['e' => metadata_exists('post', $post_id, $key) ? 1 : 0, 'v' => $now[$field]];
            }
            if (is_null($title) && (count($seo_after) === 0)) {
                return [null, 'bad_head', ''];
            }
            return [[
                'seo' => $now['seo'],
                'title' => is_string($title) ? $title : $row['post_title'],
                'seo_after' => $seo_after,
                'seo_before' => $seo_before,
            ], '', ''];
        }

        /**
         * Writes SEO meta values exactly as given: [key => value]; a value null deletes the key
         * @param int $post_id
         * @param array<string, string|null> $values
         * @return void
         */
        private function headWriteMeta($post_id, $values)
        {
            foreach ($values as $key => $value) {
                if (is_null($value)) {
                    delete_post_meta($post_id, $key);
                } else {
                    update_post_meta($post_id, $key, wp_slash($value));
                }
            }
            wp_cache_delete($post_id, 'post_meta');
        }

        /**
         * The copy "before" of the SEO meta as headWriteMeta() takes it (a key that was not there is deleted again)
         * @param array<mixed> $before [key => {e, v}]
         * @return array<string, string|null>
         */
        private function headMetaBefore($before)
        {
            $out = [];
            foreach ($before as $key => $was) {
                $out[(string)$key] = (is_array($was) && !empty($was['e'])) ? $this->opStr($was, 'v') : null;
            }
            return $out;
        }

        /**
         * Are the SEO meta values of a post exactly these? (null and '' - no value)
         * @param int $post_id
         * @param array<mixed> $values [key => value or null]
         * @return bool
         */
        private function headMetaIs($post_id, $values)
        {
            foreach ($values as $key => $value) {
                if ($this->headMeta($post_id, (string)$key) !== (is_scalar($value) ? (string)$value : '')) {
                    return false;
                }
            }
            return true;
        }

        /**
         * Sets only the title of a post (the Elementor actions: their tree and post_content are written by elWrite()), with
         * the cleaning filters off as every save of these actions
         * @param int $post_id
         * @param string $title
         * @return void
         */
        private function headSetTitle($post_id, $title)
        {
            $this->withRawSave(function () use ($post_id, $title) {
                return wp_update_post(wp_slash(['ID' => $post_id, 'post_title' => $title]), true);
            });
            clean_post_cache($post_id);
        }

        /**
         * The answer fields of a done edit with a head: head 1 and the fingerprint of the head now
         * @param int $post_id
         * @return array{head: int, head_sha256: string}
         */
        private function headDone($post_id)
        {
            $row = $this->opPostRow($post_id);
            return ['head' => 1, 'head_sha256' => is_array($row) ? $this->headSha($this->headRead($post_id, $row)) : ''];
        }

        /**
         * The text a visitor of a post reads, as the careful edits fingerprint it: the string of _elementor_data for a
         * post made in Elementor, post_content for every other post
         * @param int $post_id
         * @param array<string, string> $row opPostRow()
         * @return string
         */
        private function headText($post_id, $row)
        {
            if (get_post_meta($post_id, '_elementor_edit_mode', true) === 'builder') {
                $tree = $this->elData($post_id);
                if (is_string($tree) && ($tree !== '')) {
                    return $tree;
                }
            }
            return $row['post_content'];
        }

        /**
         * Writes SEO meta values and the title of a post and saves the post with the text it has, so the SEO plugin and
         * the page cache of the site read the head again. True when the stored head is exactly the given one and nothing
         * else of the post changed: post_content, the tree of Elementor, the excerpt, the status.
         * @param int $post_id
         * @param array<string, string> $row opPostRow() before the write
         * @param string $title
         * @param array<string, string|null> $meta
         * @return bool
         */
        private function headOnlyWrite($post_id, $row, $title, $meta)
        {
            $tree = $this->elData($post_id);
            try {
                $this->headWriteMeta($post_id, $meta);
                $this->headSetTitle($post_id, $title);
            } catch (\Throwable $e) {
                return false;
            }
            $saved = $this->opPostRow($post_id);
            return is_array($saved) && ($saved['post_title'] === $title) && ($saved['post_content'] === $row['post_content'])
                && ($saved['post_excerpt'] === $row['post_excerpt']) && ($saved['post_status'] === $row['post_status'])
                && ($this->elData($post_id) === $tree) && $this->headMetaIs($post_id, $meta);
        }

        /**
         * Puts a post back after a failed headOnlyWrite(): the SEO meta, the title, and the text and the tree of
         * Elementor byte for byte if a filter of the site changed them on the save. True when all of it is as before.
         * @param int $post_id
         * @param array<string, string> $row opPostRow() before the write
         * @param string|null $tree elData() before the write
         * @param array<string, string|null> $meta the SEO meta before the write
         * @return bool
         */
        private function headOnlyRestore($post_id, $row, $tree, $meta)
        {
            global $wpdb;
            $before = ['post_content' => $row['post_content'], 'post_title' => $row['post_title'], 'post_excerpt' => $row['post_excerpt']];
            try {
                $this->headWriteMeta($post_id, $meta);
                $this->opSave($post_id, $before, true);
                if (is_string($tree) && ($this->elData($post_id) !== $tree)) {
                    $wpdb->update($wpdb->postmeta, ['meta_value' => $tree], ['post_id' => $post_id, 'meta_key' => self::EL_DATA_META]);
                    wp_cache_delete($post_id, 'post_meta');
                }
            } catch (\Throwable $e) {
                // the check below tells
            }
            $back = $this->opPostRow($post_id);
            return is_array($back) && $this->opSame($back, $before) && ($this->elData($post_id) === $tree) && $this->headMetaIs($post_id, $meta);
        }

        /**
         * Webhook action "patch_head": changes only the head of a published post - its title and, with Yoast SEO or Rank
         * Math, its SEO title and meta description (head_json, as patch_post takes it) - and not one byte of its text.
         * For a post whose text cannot be edited part by part (columns of Elementor, another page builder) and for a
         * change that needs no new text. base_sha256 is the sha256 of the text the change was made for (headText()): a
         * post that changed since is not touched. The copy "before" of the title and the meta goes into the row of the
         * key first; undo_patch puts it back.
         * @param array<mixed> $data
         * @return array<string, mixed>
         */
        private function patchHead($data)
        {
            $key = $this->opKey($data);
            if ($key === '') {
                return ['result' => 0, 'error' => 'bad_key'];
            }
            $this->opCleanUp();
            $post_id = (isset($data['post_id']) && is_numeric($data['post_id'])) ? (int)$data['post_id'] : 0;
            $record = ['t' => time(), 's' => 'started', 'a' => 'patch_head', 'since' => time(), 'post_id' => $post_id] + (is_array($data['_edit_guard'] ?? null) ? $data['_edit_guard'] : []);
            if (!$this->opClaim($key, $record)) {
                $old = $this->opRead($key);
                return is_array($old) ? $this->opRepeat($old, 'patch_head') : ['result' => 0, 'error' => 'op_store_failed'];
            }
            $fail = function ($answer) use ($key, &$record) {
                $record['s'] = 'failed';
                $record['answer'] = $answer;
                if (!isset($answer['restored']) || ($answer['restored'] === 1)) {
                    // the post is as before: no copy to keep (a failed restore keeps it for a person)
                    unset($record['undo']);
                }
                $this->opWrite($key, $record);
                return $answer;
            };

            $base = strtolower($this->changesParam($data, 'base_sha256'));
            if (!preg_match('/^[0-9a-f]{64}$/', $base) || !isset($data['head_json'])) {
                return $fail(['result' => 0, 'error' => 'bad_request']);
            }
            // a published post without a password, made in any editor: its text is not touched
            $row = ($post_id > 0) ? $this->opPostRow($post_id) : null;
            if (!is_array($row) || !in_array($row['post_type'], $this->getPostTypes(), true)) {
                return $fail(['result' => 0, 'error' => 'post_not_found']);
            }
            if ($row['post_status'] !== 'publish') {
                return $fail(['result' => 0, 'error' => 'not_published']);
            }
            if ($row['post_password'] !== '') {
                return $fail(['result' => 0, 'error' => 'password']);
            }
            $current = hash('sha256', $this->headText($post_id, $row));
            if ($current !== $base) {
                return $fail(['result' => 0, 'error' => 'version_mismatch', 'current_sha256' => $current]);
            }
            list($head, $error, $head_now) = $this->headPlan($data['head_json'], $post_id, $row);
            if (!is_array($head)) {
                return $fail(($head_now !== '') ? ['result' => 0, 'error' => $error, 'current_head_sha256' => $head_now] : ['result' => 0, 'error' => $error]);
            }
            $before = $this->headMetaBefore($head['seo_before']);
            if (($head['title'] === $row['post_title']) && $this->headMetaIs($post_id, $head['seo_after'])) {
                return $fail(['result' => 0, 'error' => 'bad_head', 'reason' => 'no_change']);
            }

            $record['before_sha256'] = $current;
            if (isset($data['expected_after']) && $data['expected_after'] !== $current) {
                return $fail(['result'=>0,'error'=>'unexpected_result']);
            }
            $record['after_sha256'] = $current;
            $record['undo'] = [
                'title' => base64_encode($row['post_title']),
                'head' => ['seo_before' => $head['seo_before']],
            ];
            $record['head'] = ['seo' => $head['seo'], 'title' => $head['title'], 'seo_after' => $head['seo_after']];
            if (!$this->opWrite($key, $record)) {
                return $fail(['result' => 0, 'error' => 'op_store_failed']);
            }

            $this->opTimeLimit();
            $tree = $this->elData($post_id);
            if (!$this->headOnlyWrite($post_id, $row, $head['title'], $head['seo_after'])) {
                $restored = $this->headOnlyRestore($post_id, $row, $tree, $before);
                return $fail(['result' => 0, 'error' => 'save_changed_other', 'restored' => $restored ? 1 : 0]);
            }

            $saved = $this->opPostRow($post_id);
            $record['s'] = 'done';
            $record['answer'] = [
                'result' => 1,
                'post_id' => $post_id,
                'before_sha256' => $current,
                'after_sha256' => $current,
                'modified_gmt' => is_array($saved) ? $saved['post_modified_gmt'] : '',
                'url' => get_permalink($post_id),
                'op' => 'done',
            ];
            $record['answer'] += $this->headDone($post_id);
            $this->opWrite($key, $record);
            return $record['answer'];
        }

        /**
         * The undo of a done patch_head (undo_patch with undo_of = its key): the title and the SEO meta go back to the
         * copy "before", only while they are exactly what that patch wrote. The text of the post is not read for this and
         * not touched. The answer of the undo; undoPatch() writes it into the row of the key $key.
         * @param string $key
         * @param string $of
         * @param array<string, mixed> $patch the row of the patch_head
         * @return array<string, mixed>
         */
        private function undoHead($key, $of, $patch)
        {
            $this->opTouch($of);
            $state = $this->opStr($patch, 's');
            if ($state === 'expired') {
                return ['result' => 0, 'error' => 'undo_expired'];
            }
            $head = (isset($patch['head']) && is_array($patch['head'])) ? $patch['head'] : null;
            $undo = (isset($patch['undo']) && is_array($patch['undo'])) ? $patch['undo'] : null;
            if (($state !== 'done') || !is_array($head) || !is_array($undo) || !isset($undo['title'], $undo['head']) || !is_array($undo['head'])
                || !isset($undo['head']['seo_before'], $head['seo_after']) || !is_array($undo['head']['seo_before']) || !is_array($head['seo_after'])
            ) {
                return ['result' => 0, 'error' => 'op_not_done'];
            }
            if (!empty($patch['undone_by'])) {
                return ['result' => 0, 'error' => 'already_undone', 'undone_by' => $this->opStr($patch, 'undone_by')];
            }
            $post_id = $this->opInt($patch, 'post_id');
            $title_before = (string)base64_decode($this->opStr($undo, 'title'), true);
            $meta_before = $this->headMetaBefore($undo['head']['seo_before']);
            $meta_after = [];
            foreach ($head['seo_after'] as $k => $v) {
                $meta_after[(string)$k] = is_scalar($v) ? (string)$v : '';
            }
            $row = $this->opPostRow($post_id);
            if (!is_array($row) || in_array($row['post_status'], ['trash', 'auto-draft', 'inherit'], true)) {
                return ['result' => 0, 'error' => 'post_not_found'];
            }
            $done = function () use ($key, $of, $patch, $post_id) {
                $patch['undone_by'] = $key;
                $this->opWrite($of, $patch);
                return [
                    'result' => 1,
                    'post_id' => $post_id,
                    'after_sha256' => $this->opStr($patch, 'before_sha256'),
                    'url' => get_permalink($post_id),
                    'op' => 'done',
                ];
            };
            if (($row['post_title'] === $title_before) && $this->headMetaIs($post_id, $meta_before)) {
                // already as before (put back by someone else): nothing to write
                return $done();
            }
            if (($row['post_title'] !== $this->opStr($head, 'title')) || !$this->headMetaIs($post_id, $meta_after)) {
                $now = $this->headRead($post_id, $row);
                return ['result' => 0, 'error' => 'changed_since', 'current_head_sha256' => $this->headSha($now)];
            }
            if ($row['post_status'] !== 'publish') {
                return ['result' => 0, 'error' => 'not_published'];
            }

            $this->opTimeLimit();
            $tree = $this->elData($post_id);
            if (!$this->headOnlyWrite($post_id, $row, $title_before, $meta_before)) {
                // the text back as it was a moment ago if the save changed it; the head stays for a person to look at
                $this->headOnlyRestore($post_id, $row, $tree, $meta_after);
                return ['result' => 0, 'error' => 'save_changed_other', 'restored' => 0];
            }
            return $done();
        }

        /**
         * @return array<array<string, int|string>>
         */
        public function getAuthors()
        {
            $users = get_users([
                'role__in' => ['administrator', 'author', 'editor']
            ]);
            $settings = $this->getSettings();
            $settingsUserID = isset($settings['user_id']) ? (int)$settings['user_id'] : 0;
            $result = [];
            foreach ($users as $user) {
                $data = [
                    'id' => (int)$user->ID,
                    'login' => $user->data->user_login,
                ];
                if ($settingsUserID > 0 && (int)$user->ID === $settingsUserID) {
                    $data['default'] = 1;
                }
                $result[] = $data;
            }

            return $result;
        }

        public function getPostTypes()
        {
            return array_merge(['post', 'page'], get_post_types(['public' => true, '_builtin' => false]));
        }

        /**
         * @return array<array<string, int|string>>
         */
        public function getCategories($page_type = 'post')
        {
            $taxonomies = get_object_taxonomies($page_type, 'names');
            $result = [];
            foreach ($taxonomies as $taxonomy) {
                $term_query = new WP_Term_Query([
                    'taxonomy' => $taxonomy,
                    'hide_empty' => false,
                ]);

                if (!empty($term_query->terms)) {
                    foreach ($term_query->terms as $term) {
                        if ($term->taxonomy === 'post_tag' || $term->taxonomy === 'elementor_library_type') {
                            continue;
                        }
                        $result[] = [
                            'id' => (int)$term->term_id,
                            'name' => $term->name,
                            'parent' => (int)$term->parent
                        ];
                    }
                }
            }

            return $result;
        }

        /**
         * @return \SEOWriting\APIClient
         */
        public function getAPIClient()
        {
            if (is_null($this->api_client)) {
                require_once($this->plugin_path . 'classes/api-client.php');
                $this->api_client = new \SEOWriting\APIClient($this);
            }
            return $this->api_client;
        }

        public function adminPages()
        {
            include_once($this->plugin_path . 'classes/settings-form.php');

            $form = new \SEOWriting\SettingsForm($this);
            $form->init();
        }

        public function deactivate()
        {
            if (defined('WP_UNINSTALL_PLUGIN') && (basename((string)WP_UNINSTALL_PLUGIN) === self::SEOWRITING_PHP)
                && (dirname((string)WP_UNINSTALL_PLUGIN) !== basename(__DIR__))
            ) {
                // uninstall.php of another copy of the plugin calls this: the connection belongs to this copy now
                return;
            }
            delete_option(self::SETTINGS_ACTIVATION_REDIRECT);
            wp_clear_scheduled_hook(self::CRON_REPORT_VERSION);
            if ($this->isConnected()) {
                $this->disconnect();
            }
            $this->deleteSettings();
        }

        private function writeLog($s)
        {
            if (!is_array($s)) {
                $s = [
                    'source' => $s,
                ];
            }
            $s['now'] = gmdate('Y-m-d H:i:s');
            if (!file_exists($this->log_file)) {
                @file_put_contents($this->log_file, "<?php die(); ?>\n\n");
            }
            @file_put_contents($this->log_file, seowriting_util_json_encode_unescaped($s) . "\n", FILE_APPEND);
        }

        /**
         * @static
         * @return SEOWriting
         */
        public static function i()
        {
            return new SEOWriting();
        }
    }

    SEOWriting::i();
}
