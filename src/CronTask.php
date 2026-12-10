<?php

namespace GlpiPlugin\Tonerqr;

/**
 * Ação automática do plugin (RN05): expira as reservas vencidas a cada 15 minutos.
 * O GLPI localiza o método por convenção: cron<Nome da tarefa>.
 */
class CronTask
{
    public const TASK_EXPIRE = 'ExpireReservations';

    public static function cronInfo($name)
    {
        return [
            'description' => __('Expira as reservas de toner vencidas e devolve a unidade ao saldo', 'tonerqr'),
        ];
    }

    /** @param \CronTask $task */
    public static function cronExpireReservations($task)
    {
        $n = Request::expireDue();
        $task->addVolume($n);
        $task->log(sprintf(__('%d reserva(s) expirada(s)', 'tonerqr'), $n));
        return $n > 0 ? 1 : 0;
    }

    public static function register(): void
    {
        \CronTask::register(
            self::class,
            self::TASK_EXPIRE,
            15 * MINUTE_TIMESTAMP,
            [
                'comment' => __('Expira as reservas de toner vencidas', 'tonerqr'),
                'mode'    => \CronTask::MODE_INTERNAL,
                'state'   => \CronTask::STATE_WAITING,
            ]
        );
    }

    public static function unregister(): void
    {
        \CronTask::unregister('tonerqr');
    }
}
