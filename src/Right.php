<?php

/** Direito único do plugin e seus bits. */

namespace GlpiPlugin\Pellissariplus;

use Session;

final class Right
{
    /** Nome do direito na tabela glpi_profilerights. */
    public const NAME = 'plugin_pellissariplus_planning';

    /** Abrir o Pellissari Plus e ver a própria agenda. */
    public const USE_PELLISSARIPLUS = 1;

    /** Gerir as configurações de tarefa do plugin (modelos de conclusão, regras de categoria, estados). */
    public const MANAGE_TASK_SETTINGS = 2;

    /** Definir quem aprova cada base de conhecimento (governança do fluxo de validação de bases). */
    public const MANAGE_KB_APPROVERS = 4;

    /** Ver os relatórios e a auditoria/histórico de reservas. */
    public const SEE_RESERVATION_REPORTS = 8;

    /** Ver a agenda de quem está nos mesmos grupos que eu. */
    public const READ_GROUP = 1024;

    /** Ver a agenda de qualquer usuário (perfil administrativo). */
    public const READ_ALL = 2048;

    /** Ver a agenda de quem me tem como responsável (`users_id_supervisor`). */
    public const READ_TEAM = 4096;

    /** Compartilhar a própria agenda e responder pedidos recebidos. */
    public const SHARE_OWN = 8192;

    /** Pedir acesso à agenda de outra pessoa (depende do aceite dela). */
    public const REQUEST_ACCESS = 16384;

    /** 32768 foi `READ_MANAGED_GROUP` ("gerente de grupo"), removido: ficou redundante com `READ_TEAM` (responsável direto via `users_id_supervisor`) depois que a checagem de grupo virou "sou do mesmo grupo" sem distinguir gerente de membro comum (ver `AccessPolicy::getGroupColleagues()`). O valor fica reservado, vazio — não é reaproveitado por um direito novo, para não reviver o bit em perfis que ainda o tinham marcado de uma instalação antiga. */

    /**
     * Rótulos exibidos na matriz de direitos do perfil.
     *
     * @return array<int, string>
     */
    public static function getAll(): array
    {
        return [
            self::USE_PELLISSARIPLUS     => __('Use Pellissari Plus', 'pellissariplus'),
            self::READ_TEAM              => __('See my team schedules', 'pellissariplus'),
            self::READ_GROUP             => __('See my group schedules', 'pellissariplus'),
            self::READ_ALL               => __('See all schedules', 'pellissariplus'),
            self::SHARE_OWN              => __('Share own schedule', 'pellissariplus'),
            self::REQUEST_ACCESS         => __('Request access to a schedule', 'pellissariplus'),
            self::MANAGE_TASK_SETTINGS   => __('Manage task settings', 'pellissariplus'),
            self::MANAGE_KB_APPROVERS    => __('Manage knowledge base approvers', 'pellissariplus'),
            self::SEE_RESERVATION_REPORTS => __('See reservation reports and audit', 'pellissariplus'),
        ];
    }

    /**
     * Descrições curtas de cada direito, exibidas abaixo do rótulo na aba do perfil.
     *
     * @return array<int, string>
     */
    public static function getDescriptions(): array
    {
        return [
            self::USE_PELLISSARIPLUS     => __('Open Pellissari Plus and see your own schedule. Without it, no plugin screen opens.', 'pellissariplus'),
            self::READ_TEAM              => __('See the schedule of people who report to you (direct supervisor).', 'pellissariplus'),
            self::READ_GROUP             => __('See the schedule of people in your groups.', 'pellissariplus'),
            self::READ_ALL               => __('See everyone\'s schedule (administrative profile).', 'pellissariplus'),
            self::SHARE_OWN              => __('Share your own schedule and answer access requests you receive.', 'pellissariplus'),
            self::REQUEST_ACCESS         => __('Request access to someone else\'s schedule (subject to their approval).', 'pellissariplus'),
            self::MANAGE_TASK_SETTINGS   => __('Manage the plugin task settings: completion templates, category rules and task states.', 'pellissariplus'),
            self::MANAGE_KB_APPROVERS    => __('Set who approves each knowledge base and review the changes held for approval.', 'pellissariplus'),
            self::SEE_RESERVATION_REPORTS => __('See the reservation reports and the reservation audit/history.', 'pellissariplus'),
        ];
    }

    /**
     * Retorna apenas os direitos cujas features estão habilitadas na configuração global do plugin.
     *
     * @return array<int, string>
     */
    public static function getFilteredForFeatures(): array
    {
        $all      = self::getAll();
        $filtered = [self::USE_PELLISSARIPLUS => $all[self::USE_PELLISSARIPLUS]];

        if (Settings::isFeatureEnabled('feature_planning')) {
            $filtered[self::READ_TEAM]       = $all[self::READ_TEAM];
            $filtered[self::READ_GROUP]      = $all[self::READ_GROUP];
            $filtered[self::READ_ALL]        = $all[self::READ_ALL];
            $filtered[self::SHARE_OWN]       = $all[self::SHARE_OWN];
            $filtered[self::REQUEST_ACCESS]  = $all[self::REQUEST_ACCESS];
        }

        // Gestão de tarefas: não é controlada por feature flag, sempre disponível.
        $filtered[self::MANAGE_TASK_SETTINGS] = $all[self::MANAGE_TASK_SETTINGS];

        if (Settings::isFeatureEnabled('feature_reservations')) {
            $filtered[self::SEE_RESERVATION_REPORTS] = $all[self::SEE_RESERVATION_REPORTS];
        }

        if (Settings::isTrue('kb_approval_enabled')) {
            $filtered[self::MANAGE_KB_APPROVERS] = $all[self::MANAGE_KB_APPROVERS];
        }

        return $filtered;
    }

    /** Conjunto concedido ao(s) perfil(is) Super-Admin na instalação, para que quem instalou o plugin consiga usá-lo sem passar antes por Administração > Perfis. */
    public static function all(): int
    {
        return self::USE_PELLISSARIPLUS
            | self::READ_TEAM
            | self::READ_GROUP
            | self::READ_ALL
            | self::SHARE_OWN
            | self::REQUEST_ACCESS
            | self::MANAGE_TASK_SETTINGS
            | self::MANAGE_KB_APPROVERS
            | self::SEE_RESERVATION_REPORTS;
    }

    /** Bits introduzidos na 2.1.0 — usados no upgrade para concedê-los a quem já tinha o plugin. */
    public static function addedIn210(): int
    {
        return self::MANAGE_TASK_SETTINGS
            | self::MANAGE_KB_APPROVERS
            | self::SEE_RESERVATION_REPORTS;
    }

    public static function has(int $right): bool
    {
        return Session::haveRight(self::NAME, $right);
    }

    /** Porta de entrada: sem isto, nenhuma tela do plugin abre. */
    public static function canUse(): bool
    {
        return self::has(self::USE_PELLISSARIPLUS);
    }

    /** Pode gerir as configurações de tarefa do plugin? Direito próprio ou o nativo `config`. */
    public static function canManageTaskSettings(): bool
    {
        return self::has(self::MANAGE_TASK_SETTINGS) || Session::haveRight('config', UPDATE);
    }

    /**
     * Pode definir aprovadores de bases de conhecimento? Direito próprio ou a
     * ADMINISTRAÇÃO nativa da KB (KNOWBASEADMIN).
     *
     * NÃO usar `knowbase` UPDATE como fallback: editar artigos é justamente o que
     * a aprovação controla. Com UPDATE, qualquer editor não-aprovador podia trocar
     * os aprovadores (inclusive por si mesmo) e contornar toda a retenção.
     */
    public static function canManageKbApprovers(): bool
    {
        return self::has(self::MANAGE_KB_APPROVERS)
            || Session::haveRight(\KnowbaseItem::$rightname, \KnowbaseItem::KNOWBASEADMIN);
    }

    /** Pode ver relatórios/auditoria de reservas pelo direito de perfil? */
    public static function canSeeReservationReports(): bool
    {
        return self::has(self::SEE_RESERVATION_REPORTS);
    }
}
