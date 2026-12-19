<?php
/* Plugin Name: WP Dashboard Connector
   Description: Secure status + actions endpoint for your central dashboard.
   Version: 1.3
   Setup: open Settings > WP Dashboard, copy the key into your dashboard. (Or define WPDASH_KEY in wp-config.php.) */
if (!defined('ABSPATH')) exit;

function wpdash_get_key() {
  if (defined('WPDASH_KEY') && WPDASH_KEY) return WPDASH_KEY;
  return (string) get_option('wpdash_key', '');
}
function wpdash_auth() {
  $k = wpdash_get_key();
  $h = $_SERVER['HTTP_X_WPDASH_KEY'] ?? '';
  return $k && hash_equals($k, $h);
}

add_action('admin_menu', function () {
  add_options_page('WP Dashboard Connector', 'WP Dashboard', 'manage_options', 'wpdash', 'wpdash_settings_page');
});
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($l) {
  array_unshift($l, '<a href="' . esc_url(admin_url('options-general.php?page=wpdash')) . '">Get key</a>');
  return $l;
});
function wpdash_settings_page() {
  if (!current_user_can('manage_options')) return;
  if (isset($_POST['wpdash_regen']) && check_admin_referer('wpdash_regen')) {
    update_option('wpdash_key', wp_generate_password(40, false, false), false);
  }
  $const = defined('WPDASH_KEY') && WPDASH_KEY;
  $k = wpdash_get_key();
  if (!$k) { $k = wp_generate_password(40, false, false); update_option('wpdash_key', $k, false); }
  echo '<div class="wrap"><h1>WP Dashboard Connector</h1>';
  echo '<p>Copy this key and paste it into your dashboard when you add this site.</p>';
  echo '<input type="text" readonly value="' . esc_attr($k) . '" style="width:440px;max-width:100%;font-family:monospace" onclick="this.select()">';
  if ($const) {
    echo '<p><em>This key comes from wp-config.php (WPDASH_KEY).</em></p>';
  } else {
    echo '<form method="post" style="margin-top:14px">';
    wp_nonce_field('wpdash_regen');
    echo '<button class="button" name="wpdash_regen" value="1" onclick="return confirm(\'Generate a new key? You must update it in the dashboard.\')">Generate new key</button></form>';
  }
  echo '</div>';
}

add_action('rest_api_init', function () {
  register_rest_route('wpdash/v1', '/status', ['methods' => 'GET', 'permission_callback' => 'wpdash_auth',
    'callback' => function () {
      global $wpdb, $wp_version;
      require_once ABSPATH . 'wp-admin/includes/update.php';
      wp_update_plugins(); wp_update_themes(); wp_version_check();
      $core = get_core_updates(); $core = ($core && isset($core[0]->response) && $core[0]->response === 'upgrade') ? 1 : 0;
      $p = get_site_transient('update_plugins'); $t = get_site_transient('update_themes');
      $db = $wpdb->get_var($wpdb->prepare("SELECT SUM(data_length+index_length)/1048576 FROM information_schema.tables WHERE table_schema=%s", DB_NAME));
      $auto = $wpdb->get_var("SELECT SUM(LENGTH(option_value))/1024 FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto')");
      require_once ABSPATH . 'wp-admin/includes/plugin.php';
      $all = get_plugins(); $act = []; $inact = []; $pout = []; $tout = []; $atop = [];
      foreach ($all as $f => $d) { if (is_plugin_active($f)) $act[] = $d['Name']; else $inact[] = $d['Name']; }
      foreach (($p->response ?? []) as $f => $o) { $pout[] = ['file' => $f, 'name' => $all[$f]['Name'] ?? $f, 'from' => $all[$f]['Version'] ?? '', 'to' => $o->new_version ?? '']; }
      foreach (($t->response ?? []) as $slug => $o) { $th = wp_get_theme($slug); $tout[] = ['name' => $th->exists() ? $th->get('Name') : $slug, 'from' => $th->exists() ? $th->get('Version') : '', 'to' => is_array($o) ? ($o['new_version'] ?? '') : '']; }
      $top = $wpdb->get_results("SELECT option_name, LENGTH(option_value)/1024 AS kb FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto') ORDER BY LENGTH(option_value) DESC LIMIT 5");
      foreach ((array) $top as $r) { $atop[] = ['name' => $r->option_name, 'kb' => round((float) $r->kb)]; }
      $log = WP_CONTENT_DIR . '/debug.log';
      return ['wp_version' => $wp_version, 'php_version' => PHP_VERSION, 'updates_core' => $core,
        'updates_plugins' => count($p->response ?? []), 'updates_themes' => count($t->response ?? []),
        'db_size_mb' => round((float)$db, 1), 'autoload_kb' => round((float)$auto),
        'error_log_kb' => file_exists($log) ? round(filesize($log) / 1024) : 0,
        'wp_debug' => defined('WP_DEBUG') && WP_DEBUG, 'admin_user' => (bool) username_exists('admin'),
        'xmlrpc' => (bool) apply_filters('xmlrpc_enabled', true), 'inactive_plugins' => max(0, count(get_plugins()) - count((array) get_option('active_plugins', []))),
        'active_plugins' => $act, 'inactive_list' => $inact, 'plugins_outdated' => $pout, 'themes_outdated' => $tout, 'autoload_top' => $atop,
        'revisions' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='revision'")];
    }]);

  register_rest_route('wpdash/v1', '/action', ['methods' => 'POST', 'permission_callback' => 'wpdash_auth',
    'callback' => function ($r) {
      global $wpdb; $a = $r->get_param('action');
      if ($a === 'clear_cache') {
        wp_cache_flush();
        if (function_exists('rocket_clean_domain')) rocket_clean_domain();
        if (function_exists('w3tc_flush_all')) w3tc_flush_all();
        if (function_exists('wp_cache_clear_cache')) wp_cache_clear_cache();
        do_action('litespeed_purge_all');
        return ['ok' => true];
      }
      if ($a === 'cleanup_db') {
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'");
        $wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_type='revision'");
        $wpdb->query("DELETE FROM {$wpdb->posts} WHERE post_status='auto-draft'");
        return ['ok' => true];
      }
      if ($a === 'update_plugin') {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        $file = (string) $r->get_param('plugin');
        wp_update_plugins();
        $upd = get_site_transient('update_plugins');
        if (!$file || !isset($upd->response[$file]) || $file === plugin_basename(__FILE__)) {
          return new WP_REST_Response(['ok' => false, 'message' => 'No update available for this plugin'], 400);
        }
        if (!WP_Filesystem()) {
          return new WP_REST_Response(['ok' => false, 'message' => 'WordPress cannot write files directly on this host (FTP details needed)'], 500);
        }
        $up = new Plugin_Upgrader(new Automatic_Upgrader_Skin());
        $res = $up->upgrade($file);
        if (is_wp_error($res)) return new WP_REST_Response(['ok' => false, 'message' => $res->get_error_message()], 500);
        if (!$res) return new WP_REST_Response(['ok' => false, 'message' => 'Update failed'], 500);
        return ['ok' => true];
      }
      return new WP_Error('bad_action', 'Unknown action', ['status' => 400]);
    }]);
});
