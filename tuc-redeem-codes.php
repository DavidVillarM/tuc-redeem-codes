<?php
/**
 * Plugin Name: TuCursillo - Redeem Codes for LearnDash Groups
 * Description: Códigos para inscribir usuarios a LearnDash Groups (single-use o multi-use) + shortcode de canje.
 * Version: 1.1.1
 */

if (!defined('ABSPATH')) exit;

class TUC_Redeem_Codes {
  const TABLE = 'tuc_redeem_codes';
  const LOG_TABLE = 'tuc_redeem_logs';
  const DB_VERSION = '1.1.1';

  public function __construct() {
    register_activation_hook(__FILE__, [$this, 'activate']);
    add_action('plugins_loaded', [$this, 'maybe_upgrade']);
    // CSV antes de cualquier salida HTML del admin (evita mezclar JS/HTML en el .csv)
    add_action('admin_init', [$this, 'maybe_export_csv'], 1);
    add_action('admin_menu', [$this, 'admin_menu']);
    add_shortcode('tuc_redeem_code', [$this, 'shortcode_redeem']);
  }

  /**
   * Exportación temprana: sin esto, otros plugins / el propio admin pueden imprimir
   * scripts/HTML después del CSV y "ensucian" el archivo descargado.
   */
  public function maybe_export_csv() {
    if (!is_admin()) {
      return;
    }
    if (!isset($_GET['page']) || $_GET['page'] !== 'tuc-redeem-codes') {
      return;
    }
    if (!isset($_GET['tuc_export'])) {
      return;
    }
    if (!current_user_can('manage_options')) {
      return;
    }
    if (!isset($_GET['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'tuc_export_csv')) {
      return;
    }

    $batch = isset($_GET['batch']) ? sanitize_text_field(wp_unslash($_GET['batch'])) : '';
    if ($batch === '') {
      return;
    }

    global $wpdb;
    $table = $wpdb->prefix . self::TABLE;
    $rows = $wpdb->get_results($wpdb->prepare(
      "SELECT code, group_id, max_uses, uses, used_by, used_at, expires_at, batch, created_at
       FROM $table WHERE batch = %s ORDER BY id ASC",
      $batch
    ), ARRAY_A);

    while (ob_get_level()) {
      ob_end_clean();
    }

    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tuc_codes_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $batch) . '.csv"');

    $out = fopen('php://output', 'w');
    if ($out === false) {
      exit;
    }
    // BOM para Excel con UTF-8
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, array_keys($rows[0] ?? ['code' => 'code']));
    foreach ($rows as $r) {
      fputcsv($out, $r);
    }
    fclose($out);
    exit;
  }

  public function maybe_upgrade() {
    $installed = get_option('tuc_redeem_codes_db_version', '');
    if ($installed !== self::DB_VERSION) {
      $this->activate();
      update_option('tuc_redeem_codes_db_version', self::DB_VERSION);
    }
  }

  public function activate() {
    global $wpdb;
    $table = $wpdb->prefix . self::TABLE;
    $log_table = $wpdb->prefix . self::LOG_TABLE;
    $charset = $wpdb->get_charset_collate();

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $sql = "CREATE TABLE $table (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      code VARCHAR(64) NOT NULL,
      group_id BIGINT UNSIGNED NOT NULL,
      max_uses INT UNSIGNED NOT NULL DEFAULT 1,
      uses INT UNSIGNED NOT NULL DEFAULT 0,
      used_by BIGINT UNSIGNED NULL,
      used_at DATETIME NULL,
      batch VARCHAR(100) NULL,
      expires_at DATETIME NULL,
      created_at DATETIME NOT NULL,
      PRIMARY KEY (id),
      UNIQUE KEY code_unique (code),
      KEY group_id_idx (group_id),
      KEY batch_idx (batch)
    ) $charset;";
    dbDelta($sql);

    $log_sql = "CREATE TABLE $log_table (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      code VARCHAR(64) NULL,
      group_id BIGINT UNSIGNED NULL,
      batch VARCHAR(100) NULL,
      user_id BIGINT UNSIGNED NULL,
      user_name VARCHAR(190) NULL,
      user_email VARCHAR(190) NULL,
      status VARCHAR(20) NOT NULL,
      message TEXT NULL,
      meta LONGTEXT NULL,
      created_at DATETIME NOT NULL,
      PRIMARY KEY (id),
      KEY code_idx (code),
      KEY status_idx (status),
      KEY user_id_idx (user_id),
      KEY created_idx (created_at)
    ) $charset;";
    dbDelta($log_sql);
    update_option('tuc_redeem_codes_db_version', self::DB_VERSION);
  }

  public function admin_menu() {
    add_menu_page(
      'TuCursillo Codes',
      'TuCursillo Codes',
      'manage_options',
      'tuc-redeem-codes',
      [$this, 'admin_page'],
      'dashicons-tickets',
      58
    );
  }

  private function random_code($len = 14) {
      $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
      $out = '';
      for ($i = 0; $i < $len; $i++) {
        $out .= $chars[random_int(0, strlen($chars) - 1)];
      }
      return $out;
    }

  private function log_redeem_event($status, $message, $code = null, $row = null, $meta = []) {
    global $wpdb;
    $log_table = $wpdb->prefix . self::LOG_TABLE;
    $user = wp_get_current_user();
    $user_id = get_current_user_id();

    $safe_meta = wp_json_encode($meta);
    if ($safe_meta === false) {
      $safe_meta = null;
    }

    $wpdb->insert($log_table, [
      'code' => $code,
      'group_id' => isset($row['group_id']) ? (int)$row['group_id'] : null,
      'batch' => isset($row['batch']) ? $row['batch'] : null,
      'user_id' => $user_id > 0 ? $user_id : null,
      'user_name' => $user_id > 0 ? $user->display_name : null,
      'user_email' => $user_id > 0 ? $user->user_email : null,
      'status' => $status,
      'message' => $message,
      'meta' => $safe_meta,
      'created_at' => current_time('mysql'),
    ], ['%s','%d','%s','%d','%s','%s','%s','%s','%s','%s']);
  }

  public function admin_page() {
    if (!current_user_can('manage_options')) return;

    global $wpdb;
    $table = $wpdb->prefix . self::TABLE;

    // Handle generation
    if (isset($_POST['tuc_generate']) && check_admin_referer('tuc_generate_codes')) {
      $group_id  = (int)($_POST['group_id'] ?? 0);
      $qty       = (int)($_POST['qty'] ?? 0);
      $prefix    = sanitize_text_field($_POST['prefix'] ?? '');
      $code_len  = (int)($_POST['code_len'] ?? 10);
      $max_uses  = (int)($_POST['max_uses'] ?? 1);
      $batch     = sanitize_text_field($_POST['batch'] ?? '');
      $expires   = sanitize_text_field($_POST['expires_at'] ?? '');

      $code_len = max(6, min(24, $code_len));

      if ($group_id > 0 && $qty > 0 && $qty <= 2000) {
        $created = current_time('mysql');
        $expires_at = !empty($expires) ? date('Y-m-d H:i:s', strtotime($expires)) : null;

        $inserted = 0;
        $failed = 0;
        for ($i=0; $i<$qty; $i++) {
          // Reintenta si choca el UNIQUE (lotes grandes necesitan más intentos)
          $ok = false;
          for ($r=0; $r<20; $r++) {
            $code = strtoupper($prefix . $this->random_code($code_len));
            $ok = $wpdb->insert($table, [
              'code' => $code,
              'group_id' => $group_id,
              'max_uses' => max(1, $max_uses),
              'uses' => 0,
              'batch' => $batch ?: null,
              'expires_at' => $expires_at,
              'created_at' => $created,
            ], ['%s','%d','%d','%d','%s','%s','%s']);
            if ($ok) { $inserted++; break; }
          }
          if (!$ok) {
            $failed++;
          }
        }

        if ($failed > 0) {
          echo '<div class="notice notice-warning"><p>Generados: <b>'.esc_html($inserted).'</b> códigos. Fallaron: <b>'.esc_html($failed).'</b> (se reintentó autogeneración).</p></div>';
        } else {
          echo '<div class="notice notice-success"><p>Generados: <b>'.esc_html($inserted).'</b> códigos.</p></div>';
        }
      } else {
        echo '<div class="notice notice-error"><p>Revisá group_id y cantidad (máx 2000 por lote).</p></div>';
      }
    }

    // List last batches
    $batches = $wpdb->get_results("SELECT batch, COUNT(*) as total,
      SUM(CASE WHEN uses>0 THEN 1 ELSE 0 END) as redeemed
      FROM $table WHERE batch IS NOT NULL AND batch <> '' GROUP BY batch ORDER BY MAX(id) DESC LIMIT 15", ARRAY_A);
    $logs = $wpdb->get_results("SELECT code, batch, user_name, user_email, status, message, created_at
      FROM {$wpdb->prefix}" . self::LOG_TABLE . " ORDER BY id DESC LIMIT 50", ARRAY_A);

    ?>
    <div class="wrap">
      <h1>TuCursillo Redeem Codes</h1>

      <h2>Generar lote</h2>
      <form method="post">
        <?php wp_nonce_field('tuc_generate_codes'); ?>
        <table class="form-table" role="presentation">
          <tr>
            <th scope="row"><label>LearnDash Group ID</label></th>
            <td><input name="group_id" type="number" min="1" required></td>
          </tr>
          <tr>
            <th scope="row"><label>Cantidad (ej 500)</label></th>
            <td><input name="qty" type="number" min="1" max="2000" required></td>
          </tr>
          <tr>
            <th scope="row"><label>Prefix (ej CPI-MED-)</label></th>
            <td><input name="prefix" type="text" value=""></td>
          </tr>
          <tr>
            <th scope="row"><label>Longitud random (6-24)</label></th>
            <td><input name="code_len" type="number" min="6" max="24" value="10"></td>
          </tr>
          <tr>
            <th scope="row"><label>Max usos por código</label></th>
            <td><input name="max_uses" type="number" min="1" value="1">
              <p class="description">1 = single-use. Ej 500 = un solo código para 500 alumnos.</p>
            </td>
          </tr>
          <tr>
            <th scope="row"><label>Batch (nombre del lote)</label></th>
            <td><input name="batch" type="text" placeholder="BECAS25-ENERO" required></td>
          </tr>
          <tr>
            <th scope="row"><label>Expira (opcional)</label></th>
            <td><input name="expires_at" type="text" placeholder="2026-03-31 23:59"></td>
          </tr>
        </table>
        <p><button class="button button-primary" name="tuc_generate" value="1">Generar</button></p>
      </form>

      <hr>

      <h2>Exportar CSV por lote</h2>
      <p>Últimos lotes:</p>
      <ul>
        <?php if (!empty($batches)) : foreach ($batches as $b) : ?>
          <li>
            <b><?php echo esc_html($b['batch']); ?></b>
            — Total: <?php echo esc_html($b['total']); ?> / Canjeados: <?php echo esc_html($b['redeemed']); ?>
            — <a href="<?php echo esc_url(wp_nonce_url(admin_url('admin.php?page=tuc-redeem-codes&tuc_export=1&batch=' . rawurlencode($b['batch'])), 'tuc_export_csv')); ?>">Exportar CSV</a>
          </li>
        <?php endforeach; else: ?>
          <li>No hay lotes aún.</li>
        <?php endif; ?>
      </ul>

      <hr>

      <h2>Shortcode</h2>
      <p>En tu página <code>/canjear</code> poné:</p>
      <pre>[tuc_redeem_code]</pre>

      <hr>

      <h2>Últimos canjes / errores</h2>
      <div style="overflow:auto;">
        <table class="widefat striped">
          <thead>
            <tr>
              <th>Fecha</th>
              <th>Estado</th>
              <th>Código</th>
              <th>Lote</th>
              <th>Nombre</th>
              <th>Email</th>
              <th>Detalle</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!empty($logs)) : foreach ($logs as $log) : ?>
              <tr>
                <td><?php echo esc_html($log['created_at']); ?></td>
                <td><?php echo esc_html($log['status']); ?></td>
                <td><?php echo esc_html($log['code']); ?></td>
                <td><?php echo esc_html($log['batch']); ?></td>
                <td><?php echo esc_html($log['user_name']); ?></td>
                <td><?php echo esc_html($log['user_email']); ?></td>
                <td><?php echo esc_html($log['message']); ?></td>
              </tr>
            <?php endforeach; else: ?>
              <tr><td colspan="7">Sin registros aún.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php
  }

  public function shortcode_redeem() {
    if (!is_user_logged_in()) {
      return '<p>Tenés que iniciar sesión para canjear un código.</p>';
    }

    static $redeem_handled = false;
    static $redeem_msg = '';
    static $redeem_prefill = '';

    $prefill_get = isset($_GET['code']) ? sanitize_text_field($_GET['code']) : '';

    // Evita doble procesamiento si el tema/Elementor ejecuta el shortcode 2 veces en el mismo request.
    if (isset($_POST['tuc_redeem_submit']) && ! $redeem_handled) {
      $redeem_handled = true;
      if (!isset($_POST['tuc_nonce']) || !wp_verify_nonce($_POST['tuc_nonce'], 'tuc_redeem')) {
        return '<p>Error de seguridad. Recargá la página.</p>';
      }

      $code = strtoupper(trim(sanitize_text_field($_POST['tuc_code'] ?? '')));
      $redeem_msg = $this->redeem_code($code);
      $redeem_prefill = $code;
    }

    $msg = $redeem_handled ? $redeem_msg : '';
    $prefill = $redeem_handled ? $redeem_prefill : $prefill_get;

    ob_start(); ?>
      <form method="post" style="max-width:520px" class="tuc-redeem-form">
        <?php wp_nonce_field('tuc_redeem', 'tuc_nonce'); ?>
        <label for="tuc_code"><b>Ingresá tu código</b></label><br>
        <input id="tuc_code" name="tuc_code" type="text" value="<?php echo esc_attr($prefill); ?>" style="width:100%;padding:10px;margin:8px 0" required autocomplete="one-time-code">
        <button type="submit" name="tuc_redeem_submit" value="1" class="tuc-redeem-submit" style="padding:10px 14px;">Canjear</button>
      </form>
      <script>
      (function () {
        var f = document.querySelector('form.tuc-redeem-form');
        if (!f) return;
        f.addEventListener('submit', function () {
          var btn = f.querySelector('.tuc-redeem-submit');
          if (btn) { btn.disabled = true; }
        });
      })();
      </script>
      <div style="margin-top:12px;"><?php echo wp_kses_post($msg); ?></div>
    <?php
    return ob_get_clean();
  }

  private function redeem_success_message() {
    return '<p style="color:green;"><b>¡Listo!</b> Acceso habilitado. <a href="/mis-cursos">Ir a mis cursos</a></p>';
  }

  private function redeem_code($code) {
    if ($code === '' || strlen($code) < 6) {
      $this->log_redeem_event('error', 'Código inválido por longitud', $code, null);
      return '<p style="color:#b32d2e;">Código inválido.</p>';
    }

    global $wpdb;
    $table = $wpdb->prefix . self::TABLE;

    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE code = %s LIMIT 1", $code), ARRAY_A);
    if (!$row) {
      $this->log_redeem_event('error', 'Código no encontrado', $code, null);
      return '<p style="color:#b32d2e;">Código no encontrado.</p>';
    }

    // Expiración
    if (!empty($row['expires_at'])) {
      $now = current_time('timestamp');
      $exp = strtotime($row['expires_at']);
      if ($exp !== false && $now > $exp) {
        $this->log_redeem_event('error', 'Código expirado', $code, $row);
        return '<p style="color:#b32d2e;">Este código ya expiró.</p>';
      }
    }

    $user_id = get_current_user_id();
    $group_id = (int)$row['group_id'];
    $max_uses = (int)$row['max_uses'];
    $uses = (int)$row['uses'];
    $used_by = isset($row['used_by']) ? (int)$row['used_by'] : 0;

    /**
     * Idempotencia (1 uso): si este usuario ya es quien canjeó, no es error —
     * suele pasar por doble clic, doble shortcode o reintentos del navegador.
     */
    if ($max_uses === 1 && $uses >= 1 && $used_by === $user_id) {
      $this->log_redeem_event('duplicate', 'Canje ya registrado (mismo usuario, reintento)', $code, $row);
      return $this->redeem_success_message();
    }

    // Sin cupo: otro usuario lo usó (o agotado)
    if ($uses >= $max_uses) {
      $this->log_redeem_event('error', 'Código sin usos disponibles', $code, $row);
      return '<p style="color:#b32d2e;">Este código ya fue utilizado.</p>';
    }

    if (!function_exists('ld_update_group_access')) {
      $this->log_redeem_event('error', 'LearnDash no disponible', $code, $row);
      return '<p style="color:#b32d2e;">LearnDash no está disponible (falta función ld_update_group_access).</p>';
    }

    // Reserva uso de forma atómica para evitar sobrecanjes en concurrencia.
    $now_mysql = current_time('mysql');
    if ($max_uses === 1) {
      $updated = $wpdb->query($wpdb->prepare(
        "UPDATE $table
         SET uses = uses + 1, used_at = %s, used_by = %d
         WHERE id = %d AND uses < max_uses",
        $now_mysql,
        $user_id,
        (int)$row['id']
      ));
    } else {
      $updated = $wpdb->query($wpdb->prepare(
        "UPDATE $table
         SET uses = uses + 1, used_at = %s
         WHERE id = %d AND uses < max_uses",
        $now_mysql,
        (int)$row['id']
      ));
    }

    if ((int)$updated !== 1) {
      // Otro request ganó la carrera: re-leer y ver si ya quedó a nombre de este usuario.
      $row2 = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d LIMIT 1", (int)$row['id']), ARRAY_A);
      if (
        $row2
        && (int)$row2['max_uses'] === 1
        && (int)$row2['uses'] >= 1
        && isset($row2['used_by'])
        && (int)$row2['used_by'] === $user_id
      ) {
        $this->log_redeem_event('duplicate', 'Reintento tras canje exitoso (concurrencia)', $code, $row2);
        return $this->redeem_success_message();
      }

      $this->log_redeem_event('error', 'Canje falló por concurrencia o sin cupo', $code, $row, [
        'db_result' => $updated,
      ]);
      return '<p style="color:#b32d2e;">Este código ya no tiene cupo disponible.</p>';
    }

    // Agregar acceso a grupo
    ld_update_group_access($user_id, $group_id, false); // :contentReference[oaicite:1]{index=1}
    $this->log_redeem_event('success', 'Canje exitoso', $code, $row, [
      'group_id' => $group_id,
    ]);

    return $this->redeem_success_message();
  }
}

new TUC_Redeem_Codes();