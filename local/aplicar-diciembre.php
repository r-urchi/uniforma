<?php
/**
 * SOLO AMBIENTE LOCAL (Playground). Lo ejecuta local/blueprint.json con «wp eval-file».
 * Hace lo mismo que haría el admin en la web, en este orden:
 *   1) Alta de productos UNIFORMA 1.2.0: crea en borrador todas las filas «listas».
 *   2) Catálogo diciembre: revisa y carga los precios (columna sin IVA).
 *   3) Catálogo diciembre: revisa coincidencias y carga todas las fotos.
 * Escribe el resumen en /import/aplicar-diciembre.log (local/aplicar-diciembre.log).
 */
$log = fopen('/import/aplicar-diciembre.log', 'w');
$say = function ($text) use ($log) { fwrite($log, $text . "\n"); };
$call = function ($object, $method, ...$args) {
    $m = new ReflectionMethod($object, $method);
    $m->setAccessible(true);
    return $m->invoke($object, ...$args);
};
$admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'));
wp_set_current_user((int) $admins[0]);
$t0 = microtime(true);

// 1) Alta
$alta = new Uniforma_Alta_Productos_202611();
$review = $call($alta, 'review');
$say('== ALTA DE PRODUCTOS 1.2.0');
foreach ($review['rows'] as $r) {
    if ($r['state'] !== 'ready') { $say(sprintf('  -  %-55s %s', $r['name'], $r['state'] === 'exists' ? 'ya existe' : ($r['error'] ?: $r['plan']))); continue; }
    try { $res = $call($alta, 'create', $r['i']); $say(sprintf('  +  %-55s #%d %s %s', $r['name'], $res['id'], $res['sku'], $res['result'])); }
    catch (Throwable $e) { $say(sprintf('  !  %-55s ERROR %s', $r['name'], $e->getMessage())); }
}

// 2) Precios
$cat = new Uniforma_Catalogo_202612();
$_POST['mode'] = 'sin_iva';
$pr = $call($cat, 'price_review');
$say("\n== PRECIOS (" . $pr['message'] . ')');
$done = 0;
foreach ($pr['rows'] as $r) {
    if ($r['state'] !== 'ready') { $say(sprintf('  -  fila %3d %-50s %s', $r['row'], $r['name'], $r['message'])); continue; }
    $_POST['i'] = (string) $r['i'];
    try { $res = $call($cat, 'price_apply'); $done++; $say(sprintf('  $  fila %3d %-50s %s → %s', $r['row'], $r['name'], implode('/', $r['current']), $res['message'])); }
    catch (Throwable $e) { $say(sprintf('  !  fila %3d %-50s ERROR %s', $r['row'], $r['name'], $e->getMessage())); }
}
$say("  Precios cargados: $done");

// 3) Fotos
$manifest = $call($cat, 'manifest');
$selection = array();
foreach ($manifest['products'] as $item) $selection[$item['key']] = $call($cat, 'find_product', $item);
$_POST['selection'] = wp_slash(wp_json_encode($selection));
$rv = $call($cat, 'review');
$say("\n== FOTOS (" . $rv['message'] . ')');
foreach ($rv['rows'] as $r) if ($r['message'] !== 'Listo.' || !$r['images']) $say(sprintf('  -  %-50s %s', $r['product'], $r['message']));
$state = get_option(Uniforma_Catalogo_202612::STATE);
$state['started'] = true;
update_option(Uniforma_Catalogo_202612::STATE, $state, false);
$steps = 0;
while (empty($state['done'])) {
    try { $state = $call($cat, 'step', $state); }
    catch (Throwable $e) { $say('  !  ERROR ' . $e->getMessage()); break; }
    if (++$steps > 5000) { $say('  !  demasiados pasos, se corta'); break; }
}
$say(sprintf('  Productos con fotos: %d/%d · fotos nuevas %d · reutilizadas %d', $state['index'], count($state['plan']), $state['created'], $state['reused']));
$say(sprintf("\nTiempo: %.0f s", microtime(true) - $t0));
fclose($log);
