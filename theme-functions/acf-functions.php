<?php
/* ACF Functions
-------------------------------------------------------------- */

// Custom Block Categories
if (!function_exists('theme_blocks_category')) {
    function theme_blocks_category($categories, $post)
    {
        $parent     = wp_get_theme(get_template());
        $theme_name = $parent->get('Name');
        $theme_slug = get_template();

        return array_merge(
            $categories,
            array(
                array(
                    'slug'  => $theme_slug . '-blocks',
                    'title' => sprintf(__('%s Blocks', 'growthlabseotheme02'), $theme_name),
                )
            )
        );
    }
}
add_filter('block_categories_all', 'theme_blocks_category', 10, 2);

// Register Block Types with caching to prevent memory bloat during cache flushes
if (!function_exists('register_acf_blocks')) {
    function register_acf_blocks()
    {
        $cache_key    = 'theme_block_files_cache_' . get_stylesheet();
        $hash_key     = 'theme_block_files_hash_'  . get_stylesheet();

        $block_json_files = array_merge(
            glob(get_template_directory()   . '/blocks/*/block.json') ?: [],
            glob(get_stylesheet_directory() . '/blocks/*/block.json') ?: []
        );

        $current_hash = md5(implode('|', array_map(
            fn($f) => $f . ':' . filemtime($f),
            $block_json_files
        )));

        if (get_transient($hash_key) !== $current_hash) {
            delete_transient($cache_key);
        }

        // Force a rebuild during local development if the block cache is stale or if
        // the admin requests a cache clear. This helps ensure updated block.json
        // metadata is picked up immediately. The manual clear requires a valid nonce
        // (see the "Clear block cache" admin bar link).
        $clear_requested = isset($_GET['clear_block_cache'])
            && current_user_can('manage_options')
            && wp_verify_nonce($_GET['_wpnonce'] ?? '', 'clear_block_cache');

        if (is_admin() && (defined('WP_DEBUG') && WP_DEBUG || $clear_requested)) {
            delete_transient($cache_key);
            delete_transient($hash_key);
        }

        $block_files = get_transient($cache_key);

        if ($block_files === false) {
            $block_files = [];

            foreach (glob(get_template_directory() . '/blocks/*/block.json') ?: [] as $block) {
                $data = json_decode(file_get_contents($block), true);
                if (!empty($data['name'])) {
                    $block_files[$data['name']] = dirname($block);
                }
            }

            foreach (glob(get_stylesheet_directory() . '/blocks/*/block.json') ?: [] as $block) {
                $data = json_decode(file_get_contents($block), true);
                if (!empty($data['name'])) {
                    $block_files[$data['name']] = dirname($block);
                }
            }

            set_transient($cache_key,  $block_files,   24 * HOUR_IN_SECONDS);
            set_transient($hash_key,   $current_hash,  24 * HOUR_IN_SECONDS);
        }

        global $acf_block_dirs;
        $acf_block_dirs = $block_files;

        foreach ($block_files as $block_dir) {
            register_block_type($block_dir);
        }
    }
}

// Clear the block cache on theme switch. switch_theme runs after the switch, so get_stylesheet() is already the new theme: clear the caches of both themes
add_action('switch_theme', function ($new_name, $new_theme, $old_theme) {
    foreach (array($new_theme, $old_theme) as $theme) {
        if (!$theme instanceof WP_Theme) continue;
        delete_transient('theme_block_files_cache_' . $theme->get_stylesheet());
        delete_transient('theme_block_files_hash_' . $theme->get_stylesheet());
    }
}, 10, 3);

// After WordPress and plugins register their blocks and supports on init (default priority 10)
add_action('init', 'register_acf_blocks', 11);

/**
 * Load block assets only when block is present on the page
 * Optimized to prevent memory bloat during cache operations
 */

// Allow WordPress core block assets flow, so block scripts still enqueue correctly.
// Block CSS is handled by manual inlining/dequeue logic below.
add_filter('should_load_separate_core_block_assets', '__return_true');

/**
 * Dequeue block assets that aren't used on the current page
 * SIMPLIFIED: Only run for singular pages with blocks to avoid parse_blocks on every pageload
 * MODIFIED: Inline critical CSS for used blocks instead of enqueuing separate files
 */
add_action('wp_enqueue_scripts', function () {
    // Blocks of the current request, inner blocks and synced patterns included (parsed once per request)
    $blocks = get_current_post_blocks();
    if (empty($blocks)) return;

    $registered_blocks = WP_Block_Type_Registry::get_instance()->get_all_registered();
    if (empty($registered_blocks)) return;

    $blocks_in_use = array_values(array_filter(array_column($blocks, 'blockName')));

    if (empty($blocks_in_use)) return;

    $blocks_in_use = array_unique($blocks_in_use);

    // Store for later use in filters
    global $blocks_in_use_css;
    $blocks_in_use_css = $blocks_in_use;

    // Group blocks by type (e.g., 'posts-carousel' for 'acf/posts-carousel')
    $blocks_by_type = array();
    foreach ($blocks_in_use as $block_name) {
        $type = str_replace('acf/', '', $block_name); // Extract type from 'acf/type-name'
        if (!isset($blocks_by_type[$type])) {
            $blocks_by_type[$type] = array();
        }
        $blocks_by_type[$type][] = $block_name;
    }

    // Collect the CSS files per type; inline_main_critical_css() reads and combines them
    global $block_critical_css_files;
    $block_critical_css_files = array();

    foreach ($blocks_by_type as $type => $block_names) {
        $type_files = array();
        foreach ($block_names as $block_name) {
            if (str_starts_with($block_name, 'core/')) continue;
            if (!isset($registered_blocks[$block_name])) continue;

            $block_type = $registered_blocks[$block_name];
            if (!empty($block_type->style)) {
                // Read and combine CSS from block folder file (block JSON declares file:./block-min.css)
                $css_file = null;
                global $acf_block_dirs;
                if (!empty($acf_block_dirs[$block_name])) {
                    $css_file = trailingslashit($acf_block_dirs[$block_name]) . 'block-min.css';
                }

                if (empty($css_file) || !file_exists($css_file)) {
                    // Fallback: map the registered style URL to a theme file (read before the style is deregistered)
                    $style_src = wp_styles()->registered[$block_type->style]->src ?? '';
                    $css_file  = $style_src ? str_replace(get_template_directory_uri(), get_template_directory(), $style_src) : '';
                }

                // Only theme block CSS can be inlined: other blocks (e.g. from plugins) keep their stylesheet
                if (empty($css_file) || !file_exists($css_file)) continue;

                $type_files[] = $css_file;

                // Dequeue the style and the related inline CSS: the critical CSS already includes it
                wp_dequeue_style($block_type->style);
                wp_deregister_style($block_type->style);

                $inline_handle = $block_type->style . '-inline-css';
                wp_dequeue_style($inline_handle);
                wp_deregister_style($inline_handle);
            }
        }
        if (!empty($type_files)) {
            $block_critical_css_files[$type] = $type_files;
        }
    }

    $dequeued = 0;
    foreach ($registered_blocks as $block_name => $block_type) {
        if (in_array($block_name, $blocks_in_use)) continue;
        if (str_starts_with($block_name, 'core/')) continue;

        if (!empty($block_type->style))         wp_dequeue_style($block_type->style);
        if (!empty($block_type->editor_style))  wp_dequeue_style($block_type->editor_style);
        if (!empty($block_type->script))        wp_dequeue_script($block_type->script);
        if (!empty($block_type->editor_script)) wp_dequeue_script($block_type->editor_script);
        if (!empty($block_type->view_script))   wp_dequeue_script($block_type->view_script);

        $dequeued++;
        if ($dequeued > 100) break;
    }
}, 5);

/**
 * Remove style links for blocks that have CSS inlined
 */
add_filter('style_loader_tag', function ($tag, $handle) {
    global $blocks_in_use_css;

    // Skip inline <style> for core block CSS handles (already covered in critical CSS)
    $core_block_styles = array(
        'wc-blocks-style',
    );

    if (in_array($handle, $core_block_styles, true)) {
        return '';
    }

    if (empty($blocks_in_use_css)) {
        return $tag;
    }

    // Inline ACF block CSS handles can be named as '*-style-inline-css'.
    if (str_ends_with($handle, '-inline-css')) {
        $base_handle = substr($handle, 0, -strlen('-inline-css'));
        if (str_starts_with($base_handle, 'acf-')) {
            $block_name = 'acf/' . str_replace(['acf-', '-style'], '', $base_handle);
            if (in_array($block_name, $blocks_in_use_css, true)) {
                return ''; // Remove the inline <style> block
            }
        }
    }

    // Convert handle back to block name (e.g., 'acf-posts-carousel-style' -> 'acf/posts-carousel')
    if (str_starts_with($handle, 'acf-') && str_ends_with($handle, '-style')) {
        $block_name = str_replace(['acf-', '-style'], '', $handle);
        $block_name = 'acf/' . $block_name;

        if (in_array($block_name, $blocks_in_use_css, true)) {
            return ''; // Remove the <link> tag
        }
    }

    return $tag;
}, 10, 2);

/**
 * Move block scripts to footer
 */
add_action('wp_enqueue_scripts', function () {
    global $wp_scripts;

    if (empty($wp_scripts->registered)) return;

    $processed = 0;
    foreach ($wp_scripts->registered as $handle => $script) {
        if (!empty($script->src) && str_contains($script->src, '/blocks/')) {
            $wp_scripts->registered[$handle]->extra['group']    = 1;
            $wp_scripts->registered[$handle]->extra['strategy'] = 'defer';

            $processed++;
            if ($processed > 50) break;
        }
    }
}, 999);

// Add ACF Options Page. Registered on acf/init (ACF's documented hook); the capability setting limits it to admins.
add_action('acf/init', function () {
    if (!function_exists('acf_add_options_page')) return;

    acf_add_options_page(array(
        'page_title' => 'Site Options',
        'menu_title' => 'Site Options',
        'menu_slug'  => 'site_options',
        'position'   => 70,
        'capability' => 'manage_options',
        'redirect'   => false
    ));
});

if (!function_exists('my_acf_json_save_point')) {
    function my_acf_json_save_point($path)
    {
        // Field groups are saved to the active theme: the child theme's acf-json folder when a child theme is
        // active. ACF skips folders that don't exist, so create it on the first save.
        $path = get_stylesheet_directory() . '/acf-json';

        if (!is_dir($path)) {
            wp_mkdir_p($path);
        }

        return $path;
    }
}

if (!function_exists('my_acf_json_load_point')) {
    function my_acf_json_load_point($paths)
    {
        unset($paths[0]);

        $paths[] = get_template_directory() . '/acf-json';

        if (get_stylesheet_directory() !== get_template_directory()) {
            $paths[] = get_stylesheet_directory() . '/acf-json';
        }

        return $paths;
    }
}

add_filter('acf/settings/save_json', 'my_acf_json_save_point');
add_filter('acf/settings/load_json', 'my_acf_json_load_point');

/**
 * Synchronize ACF Fields after theme updates
 *
 * Runs after every deploy, whatever brought the new files (WP Pusher, Dashboard › Updates, a zip upload, Git or
 * FTP): on WP Pusher's own actions, and on the first admin or cron request that sees a new theme Version.
 *
 * Automatically imports ACF fields from parent theme respecting:
 * - Child theme overrides (if exists)
 * - Changes made in the repository
 * - MD5 hash of JSON files to detect changes
 *
 * SAFEGUARDS:
 * - Hash-based change detection (prevents unnecessary syncs)
 * - 30-second execution timeout (prevents memory bloat)
 *
 * NOTE: Multisite not supported — sync only runs when this theme
 * is the active theme in the current WordPress context.
 */
$_theme_dir = basename(dirname(__FILE__, 2));

$acf_sync = function () use ($_theme_dir) {
    if (!function_exists('acf_get_field_groups')) return;
    if (defined('ACF_DOING_SYNC')) return;
    if ($_theme_dir !== get_stylesheet() && $_theme_dir !== get_template()) return;

    global $wpdb;
    $memory_start = memory_get_usage();

    $parent_json_path = get_template_directory() . '/acf-json';
    $child_json_path  = get_stylesheet_directory() . '/acf-json';
    $is_child_theme   = $child_json_path !== $parent_json_path;

    $parent_json_files = array_filter(
        array_merge(
            glob($parent_json_path . '/group_*.json') ?: [],
            glob($parent_json_path . '/post_type_*.json') ?: [],
            glob($parent_json_path . '/taxonomy_*.json') ?: []
        ),
        fn($f) => is_readable($f)
    );

    if (empty($parent_json_files)) return;

    try {
        $content_hash = md5(implode('', array_map('md5_file', $parent_json_files)));

        $saved_hash = $wpdb->get_var(
            "SELECT option_value FROM {$wpdb->options}
             WHERE option_name = 'acf_json_parent_sync_hash'
             LIMIT 1"
        );

        if ($saved_hash === $content_hash) return;

        define('ACF_DOING_SYNC', true);

        $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
                 VALUES ('acf_json_parent_sync_hash', %s, 'no')
                 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                $content_hash
            )
        );

        $max_execution_time = 30;
        $execution_start    = microtime(true);
        $synced             = 0;
        $skipped            = 0;
        $warnings           = 0;

        add_filter('acf/settings/save_json', '__return_false', 99);

        // ─── CPTs ─────────────────────────────────────────────────────────────
        $cpt_rows = $wpdb->get_results(
            "SELECT MIN(ID) as ID, post_name FROM {$wpdb->posts}
             WHERE post_type = 'acf-post-type'
             AND post_status IN ('publish', 'acf-disabled', 'trash', 'draft')
             GROUP BY post_name"
        );
        $existing_cpt_ids  = [];
        foreach ($cpt_rows as $r) {
            $existing_cpt_ids[$r->post_name] = (int) $r->ID;
        }

        $processed_cpt_keys = [];

        foreach (glob($parent_json_path . '/post_type_*.json') ?: [] as $file) {
            if ((microtime(true) - $execution_start) > $max_execution_time) break;
            if (!is_readable($file)) {
                $warnings++;
                continue;
            }

            $json_data = json_decode(file_get_contents($file), true);
            if (empty($json_data) || !is_array($json_data)) {
                $warnings++;
                continue;
            }

            $cpt_key = $json_data['key'] ?? null;
            if (!$cpt_key || in_array($cpt_key, $processed_cpt_keys, true)) continue;
            $processed_cpt_keys[] = $cpt_key;

            $existing_id = $existing_cpt_ids[$cpt_key] ?? 0;
            if ($existing_id) $json_data['ID'] = $existing_id;

            acf_update_post_type($json_data);
            $synced++;
        }

        // ─── Taxonomies ───────────────────────────────────────────────────────
        $tax_rows = $wpdb->get_results(
            "SELECT MIN(ID) as ID, post_name FROM {$wpdb->posts}
             WHERE post_type = 'acf-taxonomy'
             AND post_status IN ('publish', 'acf-disabled', 'trash', 'draft')
             GROUP BY post_name"
        );
        $existing_tax_ids  = [];
        foreach ($tax_rows as $r) {
            $existing_tax_ids[$r->post_name] = (int) $r->ID;
        }

        $processed_tax_keys = [];

        foreach (glob($parent_json_path . '/taxonomy_*.json') ?: [] as $file) {
            if ((microtime(true) - $execution_start) > $max_execution_time) break;
            if (!is_readable($file)) {
                $warnings++;
                continue;
            }

            $json_data = json_decode(file_get_contents($file), true);
            if (empty($json_data) || !is_array($json_data)) {
                $warnings++;
                continue;
            }

            $tax_key = $json_data['key'] ?? null;
            if (!$tax_key || in_array($tax_key, $processed_tax_keys, true)) continue;
            $processed_tax_keys[] = $tax_key;

            $existing_id = $existing_tax_ids[$tax_key] ?? 0;
            if ($existing_id) $json_data['ID'] = $existing_id;

            acf_update_taxonomy($json_data);
            $synced++;
        }

        // ─── Field Groups ─────────────────────────────────────────────────────
        $groups = acf_get_field_groups();

        $rows = $wpdb->get_results(
            "SELECT MIN(ID) as ID, post_name FROM {$wpdb->posts}
             WHERE post_type = 'acf-field-group'
             AND post_status IN ('publish', 'acf-disabled', 'trash', 'draft')
             GROUP BY post_name"
        );
        $existing_ids_by_name = [];
        foreach ($rows as $r) {
            $existing_ids_by_name[$r->post_name] = (int) $r->ID;
        }

        $processed_keys = [];

        foreach ($groups as $group) {
            if ((microtime(true) - $execution_start) > $max_execution_time) break;
            if (empty($group['local']) || $group['local'] !== 'json') continue;
            if (in_array($group['key'], $processed_keys, true)) continue;
            $processed_keys[] = $group['key'];

            if ($is_child_theme && file_exists($child_json_path . '/' . $group['key'] . '.json')) {
                $skipped++;
                continue;
            }

            $json_file = $parent_json_path . '/' . $group['key'] . '.json';
            if (!file_exists($json_file) || !is_readable($json_file)) {
                $warnings++;
                continue;
            }

            $json_data = json_decode(file_get_contents($json_file), true);
            if (empty($json_data) || !is_array($json_data)) {
                $warnings++;
                continue;
            }

            $existing_id = $existing_ids_by_name[$group['key']] ?? 0;
            if ($existing_id) $json_data['ID'] = $existing_id;

            acf_import_field_group($json_data);

            if (isset($json_data['active']) && $json_data['active'] === false) {
                $group_id = $existing_id ?: (acf_get_field_group($group['key'])['ID'] ?? 0);
                if ($group_id) {
                    wp_update_post(['ID' => $group_id, 'post_status' => 'acf-disabled']);
                }
            }

            $synced++;
        }

        // ─── Cleanup ──────────────────────────────────────────────────────────
        remove_filter('acf/settings/save_json', '__return_false', 99);

        $status = $warnings === 0 ? 'OK' : 'COMPLETED WITH WARNINGS';
        error_log(
            '[ACF sync:' . $_theme_dir . '] ' . $status
                . ' — synced: ' . $synced . ', skipped: ' . $skipped . ', warnings: ' . $warnings
                . ' | mem: ' . round((memory_get_usage() - $memory_start) / 1024 / 1024, 2) . 'MB'
                . ' | peak: ' . round(memory_get_peak_usage(true) / 1024 / 1024, 2) . 'MB'
                . ' | time: ' . round(microtime(true) - $execution_start, 2) . 's'
        );
    } catch (Throwable $e) {
        remove_filter('acf/settings/save_json', '__return_false', 99);
        error_log('[ACF sync:' . $_theme_dir . '] ERROR — ' . $e->getMessage() . ' in ' . $e->getFile() . ' line ' . $e->getLine());
    }
};

// Deploys through WP Pusher
add_action('wppusher_theme_was_updated',   $acf_sync);
add_action('wppusher_theme_was_installed', $acf_sync);

// Any other deploy: once per theme version, on the first admin or cron request that runs the new files (automatic
// updates run in cron, and the request that installs an update still runs the old code). The version is stored
// before the sync so a failing sync is not retried on every request; the hash check inside $acf_sync skips the
// import when the JSON didn't change, e.g. right after WP Pusher already synced it.
add_action('wp_loaded', function () use ($acf_sync, $_theme_dir) {
    if (!is_admin() && !wp_doing_cron()) return;

    $version = (string) wp_get_theme($_theme_dir)->get('Version');
    if ($version === '' || get_option('acf_json_parent_sync_version') === $version) return;

    // Autoloaded: it is read on every admin and cron request
    update_option('acf_json_parent_sync_version', $version, true);
    $acf_sync();
});

// Allow HTML in ACF fields
add_filter('acf/shortcode/allow_unsafe_html', function () {
    return true;
}, 10, 2);
add_filter('acf/the_field/allow_unsafe_html', function () {
    return true;
}, 10, 2);
add_filter('acf/the_sub_field/allow_unsafe_html', function () {
    return true;
}, 10, 2);

if (is_admin()) {
    add_filter('acf/admin/prevent_escaped_html_notice', '__return_true');
}

/**
 * ACF Color Picker Custom Palette
 */
if (!function_exists('get_theme_color_palette_for_acf')) {
    function get_theme_color_palette_for_acf()
    {
        // Use the Customizer colors with the same defaults as color-scheme.php so both always match
        global $default_colors;

        return array(
            array('name' => 'Primary Color',    'color' => get_theme_mod('primary_color',         $default_colors['primary']['default'])),
            array('name' => 'Primary Dark',     'color' => get_theme_mod('primary_color_dark',    $default_colors['primary']['dark'])),
            array('name' => 'Primary Light',    'color' => get_theme_mod('primary_color_light',   $default_colors['primary']['light'])),
            array('name' => 'Secondary Color',  'color' => get_theme_mod('secondary_color',       $default_colors['secondary']['default'])),
            array('name' => 'Secondary Dark',   'color' => get_theme_mod('secondary_color_dark',  $default_colors['secondary']['dark'])),
            array('name' => 'Secondary Light',  'color' => get_theme_mod('secondary_color_light', $default_colors['secondary']['light'])),
            array('name' => 'Tertiary Color',   'color' => get_theme_mod('tertiary_color',        $default_colors['tertiary']['default'])),
            array('name' => 'Tertiary Dark',    'color' => get_theme_mod('tertiary_color_dark',   $default_colors['tertiary']['dark'])),
            array('name' => 'Tertiary Light',   'color' => get_theme_mod('tertiary_color_light',  $default_colors['tertiary']['light'])),
            array('name' => 'Text Color',       'color' => get_theme_mod('text_color',            $default_colors['text'])),
        );
    }
}

if (!function_exists('acf_color_picker_palette_script')) {
    function acf_color_picker_palette_script()
    {
        $colors  = get_theme_color_palette_for_acf();
        $palette = array_column($colors, 'color');
        $palette_json = json_encode($palette);
?>
        <script type="text/javascript">
            (function($) {
                if (typeof acf !== 'undefined') {
                    acf.addAction('ready', function() {
                        acf.add_filter('color_picker_args', function(args, $field) {
                            args.palettes = <?php echo $palette_json; ?>;
                            return args;
                        });
                    });
                }
            })(jQuery);
        </script>
        <style>
            .acf-color-picker .wp-picker-container .iris-palette {
                width: 100% !important;
                max-width: 100% !important;
            }
        </style>
    <?php
    }
}
add_action('acf/input/admin_head', 'acf_color_picker_palette_script');

// NOTE: The google_maps_embed_code field stores values with a base64: prefix.
// Encoding happens client-side (acf/input/admin_footer) before saving
// to prevent ModSecurity false positives with Google Maps URLs.
// DO NOT move this logic to PHP — the 403 occurs before the request reaches PHP.
//
// Selector: .acf-field[data-name="google_maps_embed_code"] input[type="text"]
// The field may be nested inside repeaters; the selector covers this via data-name.
//
// To decode on frontend output:
// if ( str_starts_with( $value, 'base64:' ) ) {
//     $value = base64_decode( substr( $value, 7 ) );
// }
add_action('acf/input/admin_footer', function () {
    ?>
    <script>
        document.addEventListener('DOMContentLoaded', function() {

            function encodeGoogleMapsFields() {
                document.querySelectorAll(
                    '.acf-field[data-name="google_maps_embed_code"] input[type="text"]'
                ).forEach(function(field) {
                    if (
                        field.value &&
                        field.value.includes('google.com/maps/embed') &&
                        !field.value.startsWith('base64:')
                    ) {
                        field.value = 'base64:' + btoa(
                            unescape(encodeURIComponent(field.value))
                        );
                    }
                });
            }

            // Classic editor
            var form = document.querySelector('#post');
            if (form) {
                form.addEventListener('submit', encodeGoogleMapsFields);
            }

            // Gutenberg
            if (typeof wp !== 'undefined' && wp.data) {
                var wasSaving = false;

                wp.data.subscribe(function() {
                    var editor = wp.data.select('core/editor');
                    if (!editor) return;

                    var isSaving = editor.isSavingPost() && !editor.isAutosavingPost();

                    if (isSaving && !wasSaving) {
                        encodeGoogleMapsFields();
                    }

                    wasSaving = isSaving;
                });
            }

        });
    </script>
<?php
});
