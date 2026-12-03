<?php
/**
 * Plugin Name: UNIFORMA - Catálogo diciembre
 * Description: Carga los precios X5/X10/X20/X50 de la lista «Precios de venta» (dic. 2026) y las fotos nuevas de los 9 catálogos (fondo beige) en los productos existentes y en los creados con «Alta de productos UNIFORMA». Puede agregar colores que muestran las fotos. No crea productos ni toca textos, talles, stock, categorías o estado.
 * Version: 1.0.0
 * Author: Web Systems
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * WC requires at least: 8.0
 */
defined('ABSPATH') || exit;

final class Uniforma_Catalogo_202612 {
    const VERSION = '1.0.0';
    const STATE = 'uniforma_catalogo_202612_state';
    const PRICE_STATE = 'uniforma_catalogo_202612_prices';
    const LOCK = 'uniforma_catalogo_202612_lock';
    const NONCE = 'uniforma_catalogo_202612';
    const BACKUP = '_uniforma_catalogo_backup_20261203';
    const PRICE_BACKUP = '_uniforma_precios_backup_20261203';
    const ALTA_MARK = '_uniforma_alta_202611';
    const PAGE = 'uniforma-catalogo-diciembre';
    const PREFIX = 'uniforma-dic2026-';
    const CAP = 'manage_woocommerce';
    private $data;
    private $prices;

    public function __construct() {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_enqueue_scripts', array($this, 'assets'));
        foreach (array('review', 'start', 'step', 'reset', 'price_review', 'price_apply', 'price_reset') as $action) {
            add_action('wp_ajax_uniforma_catdic_' . $action, function () use ($action) { $this->ajax($action); });
        }
        add_action('admin_post_uniforma_catdic_report', array($this, 'report'));
        // El buscador de productos de WooCommerce no muestra borradores; acá sí hacen falta (los productos nuevos están en borrador).
        add_filter('woocommerce_search_products_post_statuses', array($this, 'search_statuses'));
    }

    public function search_statuses($statuses) {
        if (wp_doing_ajax() && current_user_can(self::CAP) && strpos((string) wp_get_referer(), 'page=' . self::PAGE) !== false) {
            $statuses = array_values(array_unique(array_merge((array) $statuses, array('publish', 'private', 'draft', 'pending'))));
        }
        return $statuses;
    }

    private function manifest() {
        if (!$this->data) {
            $this->data = json_decode(file_get_contents(__DIR__ . '/data/fotos.json'), true);
            if (!is_array($this->data) || empty($this->data['products'])) throw new RuntimeException('No se pudo leer el paquete de fotos.');
        }
        return $this->data;
    }

    private function price_list() {
        if (!$this->prices) {
            $this->prices = json_decode(file_get_contents(__DIR__ . '/data/precios.json'), true);
            if (!is_array($this->prices) || empty($this->prices['items'])) throw new RuntimeException('No se pudo leer la lista de precios.');
        }
        return $this->prices;
    }

    public function menu() {
        add_submenu_page('woocommerce', 'Catálogo diciembre UNIFORMA', 'Catálogo diciembre UNIFORMA', self::CAP, self::PAGE, array($this, 'page'));
    }

    public function assets($hook) {
        if ($hook !== 'woocommerce_page_' . self::PAGE) return;
        wp_enqueue_script('wc-enhanced-select');
        wp_enqueue_style('woocommerce_admin_styles');
        wp_enqueue_style('uniforma-catdic', plugin_dir_url(__FILE__) . 'assets/admin.css', array(), self::VERSION);
        wp_enqueue_script('uniforma-catdic', plugin_dir_url(__FILE__) . 'assets/admin.js', array('jquery', 'wc-enhanced-select'), self::VERSION, true);
        wp_localize_script('uniforma-catdic', 'UniformaCatDic', array('url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce(self::NONCE)));
    }

    private function key($text) { return sanitize_title(remove_accents((string) $text)); }

    private function valid_product($id) {
        $id = absint($id);
        if (!$id || get_post_type($id) !== 'product') return false;
        $p = wc_get_product($id);
        if (!$p || in_array($p->get_status(), array('trash', 'auto-draft'), true)) return false;
        return $p;
    }

    /** Coincidencia segura: SKU + nombre para los existentes; marca del alta o nombre exacto para los nuevos. Si hay dudas, devuelve 0. */
    private function find_product($item) {
        if (empty($item['auto'])) return 0;
        global $wpdb;
        $names = array_map(array($this, 'key'), $item['names'] ?? array($item['name']));
        if (!empty($item['sku'])) {
            // SKU y nombre tienen que coincidir: si el SKU apunta a otro producto, la fila queda vacía para elegirla a mano.
            $id = wc_get_product_id_by_sku($item['sku']);
            if ($id) { $p = $this->valid_product($id); return $p && in_array($this->key($p->get_name()), $names, true) ? absint($id) : 0; }
        }
        $candidates = array();
        if (!empty($item['is_new'])) {
            $candidates = $wpdb->get_col($wpdb->prepare("SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type='product' AND p.post_status NOT IN ('trash','auto-draft') AND m.meta_key=%s AND m.meta_value=%s", self::ALTA_MARK, $this->key($item['name'])));
            if (count($candidates) === 1) return absint($candidates[0]);
            $candidates = array();
        }
        if (!empty($item['existing_id'])) $candidates[] = $item['existing_id'];
        foreach ($item['names'] ?? array($item['name']) as $name) {
            $candidates = array_merge($candidates, $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type='product' AND post_status NOT IN ('trash','auto-draft') AND post_title=%s", $name)));
        }
        $matches = array();
        foreach (array_unique(array_map('absint', $candidates)) as $candidate) {
            $p = $this->valid_product($candidate);
            if (!$p || !in_array($this->key($p->get_name()), $names, true)) continue;
            if (!empty($item['sku']) && $p->get_sku() && $p->get_sku() !== $item['sku']) continue;
            $matches[] = $candidate;
        }
        return count($matches) === 1 ? $matches[0] : 0;
    }

    private function status_label($p) {
        $labels = array('publish' => 'publicado', 'draft' => 'borrador', 'pending' => 'pendiente', 'private' => 'privado');
        return isset($labels[$p->get_status()]) ? $labels[$p->get_status()] : $p->get_status();
    }

    private function money($v) { return $v === '' || $v === null ? '—' : '$' . number_format((float) $v, 0, ',', '.'); }

    /* =========================================================
       Pantalla
    ========================================================= */

    public function page() {
        if (!current_user_can(self::CAP)) return;
        if (!function_exists('wc_get_product')) { echo '<div class="notice notice-error"><p>Activá WooCommerce para usar este plugin.</p></div>'; return; }
        $m = $this->manifest(); $pl = $this->price_list();
        $state = get_option(self::STATE, array());
        $pstate = get_option(self::PRICE_STATE, array());
        $url = plugin_dir_url(__FILE__) . 'images/';
        $mode = ($pstate['mode'] ?? 'sin_iva') === 'con_iva' ? 'con_iva' : 'sin_iva';
        ?>
        <div class="wrap uniforma-photos">
        <h1>UNIFORMA · Catálogo diciembre</h1>
        <div class="notice notice-warning inline"><p><strong>Orden:</strong> primero crear los productos nuevos con <em>WooCommerce &gt; Alta de productos UNIFORMA</em> (1.2.0). Después, en esta pantalla, <strong>1) precios</strong> y <strong>2) fotos</strong>. Las filas de productos nuevos se completan solas cuando el producto ya existe (en borrador está bien).</p></div>

        <h2>1. Precios (<?php echo count($pl['items']); ?> productos)</h2>
        <p>Lista: <?php echo esc_html($pl['source']); ?>. Se cargan los 4 tramos (X5, X10, X20, X50, redondeados al peso) y el precio de todas las variaciones (= X5). No cambia nada más del producto. Antes del primer cambio de cada producto se guardan sus precios anteriores.</p>
        <p><strong>Columna a usar:</strong>
            <label><input type="radio" name="uniforma-iva" value="sin_iva" <?php checked($mode, 'sin_iva'); ?>> Precio X5…X50 <strong>sin IVA</strong> (la misma escala que tiene hoy la web)</label> &nbsp;
            <label><input type="radio" name="uniforma-iva" value="con_iva" <?php checked($mode, 'con_iva'); ?>> Precio X5…X50 <strong>con IVA</strong> (+21 %)</label>
        </p>
        <details><summary>Filas de la lista que no se cargan (<?php echo count($pl['skipped']); ?>)</summary>
            <ul><?php foreach ($pl['skipped'] as $s) echo '<li><strong>Fila ' . (int) $s['row'] . ' · ' . esc_html($s['name']) . ':</strong> ' . esc_html($s['reason']) . '</li>'; ?></ul>
        </details>
        <p><button class="button" id="uniforma-price-review">Revisar precios</button>
           <button class="button button-primary" id="uniforma-price-apply" disabled>Cargar precios seleccionados</button>
           <button class="button" id="uniforma-price-reset">Reiniciar</button>
           <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uniforma_catdic_report&format=prices'), self::NONCE)); ?>">Descargar registro de precios (CSV)</a></p>
        <p id="uniforma-price-status" aria-live="polite"></p>
        <div id="uniforma-price-table"></div>

        <h2>2. Fotos (<?php echo (int) $m['summary']['files']; ?> fotos · <?php echo (int) $m['summary']['products']; ?> productos)</h2>
        <p><?php echo (int) $m['summary']['existing']; ?> existentes y <?php echo (int) $m['summary']['new']; ?> nuevos. Cada foto es el FRENTE de ese color: reemplaza las fotos anteriores de ese color (frente y espalda), pasa a ser la imagen principal y va a las variaciones de ese color. Las fotos anteriores quedan en Medios.</p>
        <details><summary>Fotos no incluidas (<?php echo count($m['pending']); ?>)</summary>
            <ul><?php foreach ($m['pending'] as $p) echo '<li><strong>' . esc_html($p['source']) . ':</strong> ' . esc_html($p['reason']) . '</li>'; ?></ul>
        </details>
        <p>Las coincidencias seguras vienen seleccionadas. Para omitir una fila, vaciala con la ×. Para asignar una vacía, buscá el producto (también aparecen los borradores).</p>
        <table class="widefat striped"><thead><tr><th>Fotos</th><th>Producto del paquete</th><th>Producto en la web</th></tr></thead><tbody>
        <?php foreach ($m['products'] as $item):
            $id = isset($state['selection']) && array_key_exists($item['key'], $state['selection']) ? absint($state['selection'][$item['key']]) : $this->find_product($item);
            $p = $id ? $this->valid_product($id) : false; ?>
            <tr><td class="uniforma-thumbs"><?php foreach ($item['images'] as $image): ?>
                <figure><img src="<?php echo esc_url($url . $image['filename']); ?>" alt="" loading="lazy"><figcaption><?php echo esc_html($image['view'] === 'frente' ? $image['color'] : $image['view']); ?></figcaption></figure>
            <?php endforeach; ?></td>
            <td><strong><?php echo esc_html($item['name']); ?></strong><br><small><?php echo esc_html($item['sku'] ?: 'Nuevo (Alta de productos)'); ?> · <?php echo esc_html(implode(', ', array_unique(array_column($item['images'], 'source')))); ?></small>
                <?php if (!empty($item['note'])) echo '<br><small class="uniforma-note">' . esc_html($item['note']) . '</small>'; ?></td>
            <td><select class="wc-product-search uniforma-target" data-key="<?php echo esc_attr($item['key']); ?>" data-placeholder="Buscar producto…" data-action="woocommerce_json_search_products" data-allow_clear="true" style="width:100%">
                <?php if ($p): ?><option value="<?php echo absint($id); ?>" selected><?php echo esc_html($p->get_name() . ' (#' . $id . ', ' . $this->status_label($p) . ')'); ?></option><?php endif; ?>
            </select></td></tr>
        <?php endforeach; ?></tbody></table>
        <p><button class="button" id="uniforma-review">Revisar coincidencias</button></p>
        <div id="uniforma-review-results" aria-live="polite"></div>
        <h3>Cargar fotos</h3>
        <p>Mantené esta pestaña abierta. Si la conexión se interrumpe, podés reanudar.</p>
        <progress id="uniforma-progress" value="0" max="100"></progress>
        <p id="uniforma-status" aria-live="polite"><?php echo !empty($state['started']) ? 'Hay una ejecución guardada. Podés reanudarla.' : 'Primero revisá las coincidencias.'; ?></p>
        <button class="button button-primary" id="uniforma-start" <?php disabled(empty($state['plan'])); ?>>Iniciar / reanudar carga</button>
        <button class="button" id="uniforma-reset">Reiniciar progreso</button>
        <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uniforma_catdic_report'), self::NONCE)); ?>">Descargar registro de fotos (CSV)</a>
        <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uniforma_catdic_report&format=backup'), self::NONCE)); ?>">Descargar respaldo (JSON)</a>
        <p>Antes del primer cambio de cada producto se guarda su imagen principal, galería, mapa de colores, imágenes de variaciones y precios. Reiniciar no elimina ese respaldo.</p>
        </div>
        <?php
    }

    private function acquire() {
        $old = get_option(self::LOCK);
        if ($old && (int) $old < time() - 180) delete_option(self::LOCK);
        if (!add_option(self::LOCK, time(), '', false)) throw new RuntimeException('Hay otro lote en curso. Esperá unos segundos y reanudá.');
    }

    public function ajax($action) {
        if (!current_user_can(self::CAP)) wp_send_json_error(array('message' => 'No tenés permisos.'), 403);
        check_ajax_referer(self::NONCE, 'nonce');
        if (!function_exists('wc_get_product')) wp_send_json_error(array('message' => 'WooCommerce debe estar activo.'), 400);
        $locked = false; $error = null; $result = null;
        try {
            $this->acquire(); $locked = true;
            switch ($action) {
                case 'price_review': $result = $this->price_review(); break;
                case 'price_apply': $result = $this->price_apply(); break;
                case 'price_reset': delete_option(self::PRICE_STATE); $result = array('message' => 'Revisión de precios reiniciada.'); break;
                case 'review': $result = $this->review(); break;
                case 'reset': delete_option(self::STATE); $result = array('message' => 'Progreso reiniciado. Revisá las coincidencias otra vez.'); break;
                default:
                    $state = get_option(self::STATE, array());
                    if (empty($state['plan']) || ($state['version'] ?? '') !== self::VERSION) throw new RuntimeException('Primero revisá las coincidencias.');
                    if ($action === 'start') { $state['started'] = true; update_option(self::STATE, $state, false); }
                    elseif (!empty($state['started']) && empty($state['done'])) $state = $this->step($state);
                    $result = $this->public_state($state);
            }
        } catch (Throwable $e) { $error = $e->getMessage(); }
        finally { if ($locked) delete_option(self::LOCK); }
        if ($error !== null) wp_send_json_error(array('message' => $error), 400);
        wp_send_json_success($result);
    }

    /* =========================================================
       Precios
    ========================================================= */

    private function current_prices($id) {
        $out = array();
        foreach (array(5, 10, 20, 50) as $q) $out[$q] = get_post_meta($id, 'uniforma_precio_x' . $q, true);
        return $out;
    }

    private function price_review() {
        $mode = (isset($_POST['mode']) && $_POST['mode'] === 'con_iva') ? 'con_iva' : 'sin_iva';
        $rows = array(); $seen = array();
        foreach ($this->price_list()['items'] as $i => $item) {
            $item['auto'] = true; $item['names'] = array($item['name']);
            $id = $this->find_product($item);
            $new = $item[$mode];
            $row = array('i' => $i, 'row' => $item['row'], 'list_name' => $item['list_name'], 'name' => $item['name'], 'sku' => $item['sku'] ?: 'nuevo', 'note' => $item['note'],
                'new' => array_map(array($this, 'money'), $new), 'id' => 0, 'target' => '', 'current' => array(), 'state' => '', 'message' => '');
            if (!$id) { $row['state'] = 'missing'; $row['message'] = $item['is_new'] ? 'No existe todavía: crearlo con «Alta de productos» y volver a revisar.' : 'No se encontró el producto (SKU y nombre).'; $rows[] = $row; continue; }
            $p = $this->valid_product($id);
            $row['id'] = $id; $row['target'] = $p->get_name() . ' (#' . $id . ', ' . $p->get_sku() . ', ' . $this->status_label($p) . ')';
            $current = $this->current_prices($id);
            $row['current'] = array_map(array($this, 'money'), $current);
            $same = true; foreach ($new as $q => $v) if ((float) $current[$q] !== (float) $v) $same = false;
            if (isset($seen[$id])) { $row['state'] = 'missing'; $row['message'] = 'El producto ya recibe precio de la fila ' . $seen[$id] . '.'; $rows[] = $row; continue; }
            $seen[$id] = $item['row'];
            if ($same) { $row['state'] = 'same'; $row['message'] = 'Ya tiene estos precios.'; }
            else {
                $row['state'] = 'ready';
                $x5 = (float) $current[5];
                $row['message'] = $x5 > 0 ? sprintf('X5: %+.0f %%', 100 * ($new[5] - $x5) / $x5) : 'Hoy no tiene precio.';
            }
            $rows[] = $row;
        }
        update_option(self::PRICE_STATE, array('version' => self::VERSION, 'mode' => $mode, 'rows' => $rows, 'log' => (get_option(self::PRICE_STATE, array())['log'] ?? array())), false);
        $ready = count(array_filter($rows, function ($r) { return $r['state'] === 'ready'; }));
        return array('rows' => $rows, 'mode' => $mode, 'message' => $ready . ' productos con precios para cargar (' . ($mode === 'con_iva' ? 'con IVA' : 'sin IVA') . ').');
    }

    private function price_apply() {
        $state = get_option(self::PRICE_STATE, array());
        if (empty($state['rows']) || ($state['version'] ?? '') !== self::VERSION) throw new RuntimeException('Primero revisá los precios.');
        $i = isset($_POST['i']) && ctype_digit((string) $_POST['i']) ? (int) $_POST['i'] : -1;
        $items = $this->price_list()['items'];
        if (!isset($items[$i])) throw new RuntimeException('Fila inexistente.');
        $review = null; foreach ($state['rows'] as $r) if ($r['i'] === $i) $review = $r;
        if (!$review || $review['state'] !== 'ready') throw new RuntimeException('Esa fila no está lista para cargar. Volvé a revisar.');
        $p = $this->valid_product($review['id']);
        if (!$p) throw new RuntimeException('El producto #' . $review['id'] . ' ya no existe.');
        $prices = $items[$i][$state['mode']];
        $id = $p->get_id();
        if (!metadata_exists('post', $id, self::PRICE_BACKUP)) {
            $vars = array(); foreach ($p->get_children() as $vid) $vars[$vid] = get_post_meta($vid, '_regular_price', true);
            add_post_meta($id, self::PRICE_BACKUP, array('date' => current_time('mysql'), 'product_id' => $id, 'prices' => $this->current_prices($id), 'regular_price' => get_post_meta($id, '_regular_price', true), 'variations' => $vars), true);
        }
        @set_time_limit(120);
        foreach (array(5, 10, 20, 50) as $q) {
            $value = (float) $prices[$q];
            if (function_exists('uniforma_erp_set_field')) uniforma_erp_set_field('uniforma_precio_x' . $q, $value, $id);
            elseif (function_exists('update_field')) update_field('uniforma_precio_x' . $q, $value, $id);
            else update_post_meta($id, 'uniforma_precio_x' . $q, $value);
        }
        $base = wc_format_decimal($prices[5]); $updated = 0;
        if ($p->is_type('variable')) {
            foreach ($p->get_children() as $vid) {
                $v = wc_get_product($vid);
                if (!$v || $v->get_regular_price() === $base) continue;
                $v->set_regular_price($base); $v->save(); $updated++;
            }
            WC_Product_Variable::sync($id);
        } else { $p->set_regular_price($base); $p->save(); }
        if (function_exists('uniforma_sync_x5_price_to_woocommerce')) uniforma_sync_x5_price_to_woocommerce($id);
        wc_delete_product_transients($id); clean_post_cache($id);
        $msg = 'OK: X5 ' . $this->money($prices[5]) . ' · X10 ' . $this->money($prices[10]) . ' · X20 ' . $this->money($prices[20]) . ' · X50 ' . $this->money($prices[50]) . ($p->is_type('variable') ? ' · ' . $updated . ' variaciones actualizadas' : '') . '.';
        foreach ($state['rows'] as &$r) if ($r['i'] === $i) { $r['state'] = 'done'; $r['message'] = $msg; }
        unset($r);
        $state['log'][] = array('date' => current_time('mysql'), 'row' => $items[$i]['row'], 'list_name' => $items[$i]['list_name'], 'id' => $id, 'sku' => $p->get_sku(), 'product' => $p->get_name(), 'mode' => $state['mode'], 'before' => $review['current'], 'after' => $prices, 'result' => $msg);
        update_option(self::PRICE_STATE, $state, false);
        return array('i' => $i, 'message' => $msg);
    }

    /* =========================================================
       Fotos (misma lógica que «Fotos de noviembre», con las fotos nuevas)
    ========================================================= */

    private function colors($product) {
        $colors = array();
        foreach ($product->get_attributes() as $attribute) {
            if (!in_array($this->key($attribute->get_name()), array('pa_color', 'pa-color', 'color', 'colores'), true)) continue;
            if ($attribute->is_taxonomy()) {
                foreach ($attribute->get_options() as $id) {
                    $term = get_term($id, $attribute->get_name());
                    if (!$term || is_wp_error($term)) continue;
                    $colors[$this->key($term->name)] = $term->slug;
                    $colors[$this->key($term->slug)] = $term->slug;
                }
            } else foreach ($attribute->get_options() as $value) $colors[$this->key($value)] = $this->key($value);
        }
        return $colors;
    }

    private function review() {
        $previous = get_option(self::STATE, array());
        if (!empty($previous['started']) && empty($previous['done'])) throw new RuntimeException('Ya hay una ejecución guardada. Reanudala o reiniciá el progreso para cambiar las coincidencias.');
        $selection = isset($_POST['selection']) ? json_decode(wp_unslash($_POST['selection']), true) : array();
        if (!is_array($selection)) throw new RuntimeException('La selección no es válida.');
        $plan = array(); $rows = array(); $seen = array();
        foreach ($this->manifest()['products'] as $item) {
            $id = absint($selection[$item['key']] ?? 0);
            $message = ''; $images = array(); $allowed = array(); $target = 'Sin asignar';
            if (!$id) $message = 'Omitido: no se eligió producto.';
            else {
                $p = $this->valid_product($id);
                if (!$p) throw new RuntimeException($item['name'] . ': el destino #' . $id . ' no es un producto válido.');
                if (isset($seen[$id])) throw new RuntimeException('El producto #' . $id . ' fue elegido en dos filas («' . $seen[$id] . '» y «' . $item['name'] . '»). Asigná cada fila al producto correcto.');
                $seen[$id] = $item['name'];
                $target = $p->get_name() . ' (#' . $id . ', ' . $this->status_label($p) . ')';
                $live = $this->colors($p); $missing = array();
                $add = array();
                foreach ((array) ($item['add_colors'] ?? array()) as $color) if (!isset($live[$this->key($color)])) $add[$this->key($color)] = $color;
                if ($add && !$p->is_type('variable')) throw new RuntimeException($item['name'] . ': para agregar colores el producto tiene que ser variable.');
                foreach ($item['images'] as $image) {
                    if (!$this->is_view($image)) { $image['target_color'] = ''; $images[] = $image; continue; } // extra: va a la galería sin color
                    if (isset($add[$image['color_slug']])) $image['target_color'] = $image['color_slug'];
                    elseif (!isset($live[$image['color_slug']])) { $missing[] = $image['color']; continue; }
                    else $image['target_color'] = $live[$image['color_slug']];
                    $images[] = $image;
                    if ($image['view'] === 'frente' && !isset($add[$image['color_slug']])) $allowed[$image['color_slug']] = $image['target_color'];
                }
                $item['add_colors'] = array_values($add);
                if ($add) $message = 'Agrega a la ficha el color ' . implode(', ', $add) . ' (con sus talles, sin precio propio: toma el x5). ';
                if ($missing) $message .= 'Sin importar los colores que la ficha no tiene: ' . implode(', ', array_unique($missing)) . '.';
                if (!$images) $message = 'Omitido: no hay colores coincidentes. ' . $message;
                if ($images) {
                    $item['product_id'] = $id; $item['images'] = $images; $item['color_targets'] = $allowed;
                    $item['target_name'] = $p->get_name(); $item['target_sku'] = $p->get_sku();
                    $plan[] = $item;
                }
            }
            $rows[] = array('key' => $item['key'], 'sku' => $item['sku'], 'product' => $item['name'], 'target' => $target, 'images' => count($images), 'message' => $message ?: 'Listo.');
        }
        $state = array('version' => self::VERSION, 'selection' => array_map('absint', $selection), 'plan' => $plan, 'review' => $rows, 'index' => 0, 'phase' => 'images', 'offset' => 0, 'variation_offset' => 0, 'ids' => array(), 'fronts' => array(), 'done' => false, 'started' => false, 'log' => array(), 'created' => 0, 'reused' => 0, 'message' => 'Coincidencias revisadas.');
        update_option(self::STATE, $state, false);
        return array('rows' => $rows, 'ready' => count($plan), 'message' => count($plan) . ' productos preparados.');
    }

    private function backup($id) {
        if (metadata_exists('post', $id, self::BACKUP)) return;
        $p = wc_get_product($id); $variations = array();
        foreach ($this->variation_ids($id) as $vid) $variations[$vid] = get_post_meta($vid, '_thumbnail_id', true);
        $backup = array('date' => current_time('mysql'), 'product_id' => $id, 'status' => $p->get_status(), 'featured' => $p->get_image_id(), 'gallery' => $p->get_gallery_image_ids(), 'color_map' => get_post_meta($id, '_uniforma_color_image_map', true), 'variation_images' => $variations, 'colors' => array_values(array_unique(array_values($this->colors($p)))));
        if (!add_post_meta($id, self::BACKUP, $backup, true)) throw new RuntimeException('No se pudo guardar el respaldo del producto #' . $id . '.');
    }

    private function variation_ids($id) {
        return get_posts(array('post_type' => 'product_variation', 'post_parent' => $id, 'post_status' => array('publish', 'private', 'draft', 'pending'), 'fields' => 'ids', 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC'));
    }

    private function step($state) {
        @set_time_limit(60);
        $item = $state['plan'][$state['index']]; $id = $item['product_id'];
        $p = $this->valid_product($id);
        if (!$p || $p->get_sku() !== $item['target_sku'] || $p->get_name() !== $item['target_name']) throw new RuntimeException('La ficha de «' . $item['name'] . '» cambió desde la revisión. Reiniciá el progreso y revisá las coincidencias.');
        $live = $this->colors($p);
        foreach ($item['color_targets'] as $color => $target) if (($live[$color] ?? '') !== $target) throw new RuntimeException('Los colores de «' . $item['name'] . '» cambiaron. Reiniciá el progreso y revisá las coincidencias.');
        $this->backup($id);
        if ($state['phase'] === 'images' && $state['offset'] === 0 && !empty($item['add_colors']) && empty($state['colors_added'])) {
            $this->add_colors($p, $item['add_colors']);
            $live = $this->colors(wc_get_product($id));
            foreach ($item['add_colors'] as $color) if (!isset($live[$this->key($color)])) throw new RuntimeException($item['name'] . ': el color ' . $color . ' no quedó en la ficha.');
            foreach ($state['plan'][$state['index']]['images'] as &$image) {
                if ($this->is_view($image) && isset($live[$image['color_slug']])) $image['target_color'] = $live[$image['color_slug']];
            }
            unset($image);
            $state['colors_added'] = true;
            $state['message'] = $item['name'] . ': color ' . implode(', ', $item['add_colors']) . ' agregado.';
            update_option(self::STATE, $state, false);
            return $state;
        }
        $item = $state['plan'][$state['index']];
        if ($state['phase'] === 'images') {
            foreach (array_slice($item['images'], $state['offset'], 2) as $image) {
                $result = $this->attachment($image, $item['target_name']);
                $state['ids'][] = $result['id'];
                if ($image['view'] === 'frente') $state['fronts'][$image['target_color']] = $result['id'];
                $state[$result['created'] ? 'created' : 'reused']++;
                $state['offset']++;
                update_option(self::STATE, $state, false);
            }
            if ($state['offset'] >= count($item['images'])) $state['phase'] = 'apply';
        } elseif ($state['phase'] === 'apply') {
            $extras = count(array_filter($item['images'], function ($i) { return !$this->is_view($i); })) > 0;
            $this->apply_images(wc_get_product($id), $state['ids'], $state['fronts'], $extras);
            $state['variation_ids'] = $this->variation_ids($id);
            $state['phase'] = 'variations';
        } elseif ($state['phase'] === 'variations') {
            foreach (array_slice($state['variation_ids'], $state['variation_offset'], 20) as $vid) {
                $v = wc_get_product($vid);
                if ($v && $v->get_parent_id() === $id) {
                    foreach ($v->get_attributes() as $key => $color) {
                        if (!in_array($this->key($key), array('pa_color', 'pa-color', 'color', 'colores'), true)) continue;
                        $color = $this->key($color);
                        if (isset($state['fronts'][$color]) && (int) $v->get_image_id() !== (int) $state['fronts'][$color]) { $v->set_image_id($state['fronts'][$color]); $v->save(); }
                    }
                }
                $state['variation_offset']++;
            }
            if ($state['variation_offset'] >= count($state['variation_ids'])) $state['phase'] = 'finish';
        }
        $state['message'] = $item['name'] . ': ' . $state['offset'] . '/' . count($item['images']) . ' fotos; ' . $state['phase'] . '.';
        if ($state['phase'] === 'finish') {
            wc_delete_product_transients($id); clean_post_cache($id);
            $state['log'][] = array('key' => $item['key'], 'id' => $id, 'product' => $p->get_name(), 'images' => count($item['images']), 'result' => 'OK');
            $state['index']++; $state['phase'] = 'images'; $state['offset'] = 0; $state['variation_offset'] = 0; $state['ids'] = array(); $state['fronts'] = array(); $state['colors_added'] = false;
            if ($state['index'] >= count($state['plan'])) { $state['done'] = true; $state['message'] = 'Carga terminada. Revisá el registro y las fichas actualizadas. Purgá LiteSpeed Cache.'; }
        }
        update_option(self::STATE, $state, false);
        return $state;
    }

    private function term_names($product, $taxonomy) {
        $attributes = $product->get_attributes();
        if (empty($attributes[$taxonomy])) return array();
        $names = array();
        foreach ($attributes[$taxonomy]->get_options() as $term_id) {
            $term = get_term($term_id, $taxonomy);
            if ($term && !is_wp_error($term)) $names[] = $term->name;
        }
        return $names;
    }

    /**
     * Agrega colores con la misma función que usa el ERP del tema: mismo nombre, SKU, talles y colores actuales + los nuevos.
     * No manda precios, textos ni categorías, así que no se tocan; las variaciones nuevas toman el precio x5.
     */
    private function add_colors($p, $colors) {
        if (!function_exists('uniforma_erp_product_handle')) throw new RuntimeException('El tema UNIFORMA no está activo o es de una versión sin la carga de productos del ERP.');
        $current = $this->term_names($p, 'pa_color'); $sizes = $this->term_names($p, 'pa_talle');
        if (!$current || !$sizes) throw new RuntimeException($p->get_name() . ': la ficha no tiene colores y talles globales; agregá el color a mano.');
        $request = new WP_REST_Request('POST', '/uniforma/v1/product');
        $request->set_header('content-type', 'application/json');
        $request->set_body(wp_json_encode(array(
            'wooId' => $p->get_id(), 'name' => $p->get_name(), 'sku' => $p->get_sku(), 'status' => $p->get_status(),
            'colors' => array_map(function ($c) { return array('name' => $c); }, array_merge($current, $colors)), 'sizes' => $sizes,
        )));
        try { uniforma_erp_product_handle($request); }
        catch (UniformaErpException $e) { throw new RuntimeException($p->get_name() . ': no se pudo agregar el color. ' . $e->getMessage()); }
        wc_delete_product_transients($p->get_id()); clean_post_cache($p->get_id());
    }

    private function attachment($image, $product_name) {
        $filename = basename($image['filename']);
        $path = __DIR__ . '/images/' . $filename;
        if (!is_readable($path) || hash_file('sha256', $path) !== $image['sha256']) throw new RuntimeException('Archivo ausente o incompleto: ' . $filename);
        $ids = get_posts(array('post_type' => 'attachment', 'post_status' => 'inherit', 'fields' => 'ids', 'posts_per_page' => -1, 'meta_key' => '_uniforma_source_sha256', 'meta_value' => $image['sha256']));
        foreach ($ids as $id) {
            $file = get_attached_file($id);
            if ($file && is_readable($file) && hash_file('sha256', $file) === $image['sha256']) {
                $this->attachment_labels($id, $image, $product_name);
                $this->attachment_metadata($id, $file);
                return array('id' => absint($id), 'created' => false);
            }
        }
        $upload = wp_upload_bits($filename, null, file_get_contents($path));
        if (!empty($upload['error'])) throw new RuntimeException('No se pudo subir ' . $filename . ': ' . $upload['error']);
        $title = $product_name . ' - ' . ($this->is_view($image) ? $image['color'] . ' - ' . $image['view'] : $image['view']);
        $id = wp_insert_attachment(array('post_mime_type' => 'image/webp', 'post_title' => $title, 'post_status' => 'inherit'), $upload['file'], 0, true);
        if (is_wp_error($id) || !$id) throw new RuntimeException('No se pudo registrar la imagen: ' . $filename);
        // Registrar la huella antes de generar miniaturas permite reanudar tras un timeout.
        update_post_meta($id, '_uniforma_source_sha256', $image['sha256']);
        $this->attachment_labels($id, $image, $product_name);
        $this->attachment_metadata($id, $upload['file']);
        return array('id' => absint($id), 'created' => true);
    }

    private function is_view($image) { return in_array($image['view'], array('frente', 'espalda'), true); }

    private function attachment_labels($id, $image, $name) {
        // El tema detecta color y vista a partir de este nombre. Las fotos extra van sin color para que no se tomen como espalda.
        $label = self::PREFIX . $this->key($name) . '-' . ($this->is_view($image) ? $image['target_color'] . '-' . $image['view'] : $this->key($image['view'])) . '.webp';
        update_post_meta($id, '_uniforma_source_file', $label);
        update_post_meta($id, '_wp_attachment_image_alt', $name . ' ' . ($this->is_view($image) ? $image['color'] : $image['view']));
    }

    private function attachment_metadata($id, $file) {
        if (wp_get_attachment_metadata($id)) return;
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $metadata = wp_generate_attachment_metadata($id, $file);
        if (!is_array($metadata) || empty($metadata['width'])) throw new RuntimeException('WordPress no pudo procesar la imagen WebP #' . $id . '.');
        wp_update_attachment_metadata($id, $metadata);
    }

    private function image_color($id, $colors, $old_map) {
        foreach ($old_map as $color => $front) if ((int) $front === (int) $id) return $color;
        usort($colors, function ($a, $b) { return strlen($b) <=> strlen($a); });
        $sources = array(get_post_meta($id, '_uniforma_source_file', true), basename((string) get_attached_file($id)), get_post_field('post_title', $id), get_post_meta($id, '_wp_attachment_image_alt', true));
        foreach ($sources as $source) {
            $text = $this->key(pathinfo((string) $source, PATHINFO_FILENAME));
            foreach ($colors as $color) if (preg_match('/(?:^|-)' . preg_quote($color, '/') . '(?:-(?:frente|front|espalda|dorso|back)(?:$|-)|$)/', $text)) return $color;
        }
        return '';
    }

    /** Fotos de las cargas de catálogo (octubre, noviembre o esta). */
    private function is_catalog_photo($id) {
        return (bool) preg_match('/^uniforma-(oct|nov|dic)2026-/', (string) get_post_meta($id, '_uniforma_source_file', true));
    }

    /**
     * Fotos nuevas = frente de su color. Reemplazan en la galería las anteriores de ese color. Si el paquete trae fotos extra
     * (línea hombre, detalle), también reemplazan las extras sin color de cargas anteriores. La principal pasa a ser una foto nueva.
     */
    private function apply_images($p, $ids, $fronts, $extras) {
        $id = $p->get_id();
        $old_map = json_decode(get_post_meta($id, '_uniforma_color_image_map', true), true);
        if (!is_array($old_map)) $old_map = array();
        $colors = array_values(array_unique(array_merge(array_keys($old_map), array_keys($fronts), array_values($this->colors($p)))));
        $old_featured = $p->get_image_id();
        $featured_color = $old_featured ? $this->image_color($old_featured, $colors, $old_map) : '';
        $first = $fronts ? reset($fronts) : reset($ids);
        $featured = isset($fronts[$featured_color]) ? $fronts[$featured_color] : $first;
        $drop = function ($old_id) use ($ids, $fronts, $extras, $colors, $old_map) {
            if (in_array((int) $old_id, array_map('intval', $ids), true)) return false;
            $color = $this->image_color($old_id, $colors, $old_map);
            if ($color !== '' && isset($fronts[$color])) return true;
            return $color === '' && $extras && $this->is_catalog_photo($old_id);
        };
        $keep = array();
        foreach ($p->get_gallery_image_ids() as $old_id) if (!$drop($old_id)) $keep[] = $old_id;
        if ($old_featured && (int) $old_featured !== (int) $featured && !$drop($old_featured)) $keep[] = $old_featured; // la principal anterior de otro color queda en la galería
        $gallery = array_values(array_diff(array_unique(array_merge($ids, $keep)), array($featured)));
        $p->set_image_id(absint($featured)); $p->set_gallery_image_ids($gallery); $p->save();
        update_post_meta($id, '_uniforma_color_image_map', wp_json_encode(array_merge($old_map, $fronts)));
    }

    private function public_state($s) {
        $total = count($s['plan']);
        return array('done' => !empty($s['done']), 'percent' => !empty($s['done']) ? 100 : round(100 * $s['index'] / max(1, $total), 1), 'message' => $s['message'], 'completed' => $s['index'], 'total' => $total, 'created' => $s['created'], 'reused' => $s['reused']);
    }

    /* =========================================================
       Registros
    ========================================================= */

    private function csv_safe($values) {
        return array_map(function ($v) { $v = is_array($v) ? implode(' / ', $v) : (string) $v; return preg_match('/^[=+@\-\t\r]/', $v) ? "'" . $v : $v; }, $values);
    }

    public function report() {
        if (!current_user_can(self::CAP)) wp_die('No tenés permisos.');
        check_admin_referer(self::NONCE);
        nocache_headers();
        $format = isset($_GET['format']) ? sanitize_key($_GET['format']) : '';
        if ($format === 'backup') {
            $backups = array();
            foreach (array(self::BACKUP, self::PRICE_BACKUP) as $meta) {
                $ids = get_posts(array('post_type' => 'product', 'post_status' => array('publish', 'draft', 'private', 'pending', 'trash'), 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => $meta, 'meta_compare' => 'EXISTS'));
                foreach ($ids as $id) $backups[$meta][] = get_post_meta($id, $meta, true);
            }
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="uniforma-respaldo-catalogo-20261203.json"');
            echo wp_json_encode($backups, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE); exit;
        }
        header('Content-Type: text/csv; charset=utf-8');
        $f = fopen('php://output', 'w'); fwrite($f, "\xEF\xBB\xBF");
        if ($format === 'prices') {
            header('Content-Disposition: attachment; filename="uniforma-registro-precios-20261203.csv"');
            fputcsv($f, array('Fecha', 'Fila lista', 'Artículo en la lista', 'ID', 'SKU', 'Producto', 'Columna', 'Antes X5', 'Antes X10', 'Antes X20', 'Antes X50', 'X5', 'X10', 'X20', 'X50'), ';');
            foreach ((get_option(self::PRICE_STATE, array())['log'] ?? array()) as $l) {
                fputcsv($f, $this->csv_safe(array($l['date'], $l['row'], $l['list_name'], $l['id'], $l['sku'], $l['product'], $l['mode'] === 'con_iva' ? 'con IVA' : 'sin IVA', $l['before'][5] ?? '', $l['before'][10] ?? '', $l['before'][20] ?? '', $l['before'][50] ?? '', $l['after'][5], $l['after'][10], $l['after'][20], $l['after'][50])), ';');
            }
            fclose($f); exit;
        }
        header('Content-Disposition: attachment; filename="uniforma-registro-fotos-20261203.csv"');
        $s = get_option(self::STATE, array());
        fputcsv($f, array('SKU', 'Producto', 'Destino', 'Fotos', 'Resultado'), ';');
        foreach (($s['review'] ?? array()) as $row) {
            $result = $row['message'];
            foreach (($s['log'] ?? array()) as $log) if ($log['key'] === $row['key']) $result = 'OK. ' . $result;
            fputcsv($f, $this->csv_safe(array($row['sku'] ?: 'nuevo', $row['product'], $row['target'], $row['images'], $result)), ';');
        }
        fclose($f); exit;
    }
}
new Uniforma_Catalogo_202612();
