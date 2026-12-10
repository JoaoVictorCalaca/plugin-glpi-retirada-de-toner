<?php

/**
 * Processo de apoio do teste de concorrência: confirma uma entrega e imprime o resultado.
 * Uso: php deliver_worker.php <payload> <users_id> <start_at_microtime>
 * Todos os workers esperam o mesmo instante para disparar quase juntos.
 */

require dirname(__DIR__) . '/bootstrap.php';

use GlpiPlugin\Tonerqr\Request;

[$script, $payload, $users_id, $start_at] = $argv;

while (microtime(true) < (float) $start_at) {
    usleep(500);
}

$res = Request::deliver($payload, (int) $users_id, false, true);

echo 'RESULT:' . json_encode([
    'ok'            => $res['ok'],
    'state'         => $res['state'],
    'cartridges_id' => $res['cartridges_id'],
    'user'          => (int) $users_id,
]) . "\n";
