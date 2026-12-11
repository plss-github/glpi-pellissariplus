<?php

/** Serviço de domínio da CONFIGURAÇÃO do plugin: a gravação das chaves globais, cores por tipo, destinatários do relatório de reservas, tipos habilitados e a regra de categoria de tarefa. */

namespace GlpiPlugin\Pellissariplus\Service;

use GlpiPlugin\Pellissariplus\CustomEventTypes;
use GlpiPlugin\Pellissariplus\EventTypes;
use GlpiPlugin\Pellissariplus\Settings;

final class ConfigService
{
    /**
     * Grava as configurações gerais do plugin a partir do POST do formulário.
     *
     * @param array<string, mixed> $post
     */
    public static function saveSettings(array $post): void
    {
        Settings::save($post);

        if (isset($post['type_color']) && is_array($post['type_color'])) {
            Settings::saveTypeColors($post['type_color']);
        }
        if (isset($post['reservation_type_color']) && is_array($post['reservation_type_color'])) {
            Settings::saveReservationTypeColors($post['reservation_type_color']);
        }

        if (($post['reservation_report_user_ids_defined'] ?? '') === '1') {
            $users = $post['reservation_report_user_ids'] ?? [];
            Settings::saveReservationReportUserIds(is_array($users) ? $users : [$users]);
        }

        if (($post['reservation_report_group_ids_defined'] ?? '') === '1') {
            $groups = $post['reservation_report_group_ids'] ?? [];
            Settings::saveReservationReportGroupIds(is_array($groups) ? $groups : [$groups]);
        }

        if (($post['enabled_types_defined'] ?? '') === '1') {
            $enabled  = $post['enabled_types'] ?? [];
            $enabled  = is_array($enabled) ? $enabled : [$enabled];

            $disabled = array_diff(EventTypes::getBuiltin(), $enabled);
            Settings::saveDisabledTypes($disabled);
        }
    }

    /**
     * Cria um tipo de compromisso customizado a partir do POST da mini-CRUD (aba Planejamento).
     *
     * @param array<string, mixed> $post
     */
    public static function createCustomType(array $post): bool
    {
        $name = trim((string) ($post['pl_ct_name'] ?? ''));
        if ($name === '') {
            return false;
        }

        return CustomEventTypes::create(
            $name,
            (string) ($post['pl_ct_icon'] ?? ''),
            (string) ($post['pl_ct_color'] ?? '')
        ) > 0;
    }

    /**
     * Atualiza um tipo customizado (nome/ícone/cor/ativo).
     *
     * @param array<string, mixed> $post
     */
    public static function updateCustomType(array $post): bool
    {
        $id = (int) ($post['pl_ct_id'] ?? 0);
        if ($id <= 0) {
            return false;
        }

        return CustomEventTypes::update(
            $id,
            (string) ($post['pl_ct_name'] ?? ''),
            (string) ($post['pl_ct_icon'] ?? ''),
            (string) ($post['pl_ct_color'] ?? ''),

            isset($post['pl_ct_active'])
        );
    }

    /**
     * Remove um tipo customizado.
     *
     * @param array<string, mixed> $post
     */
    public static function deleteCustomType(array $post): bool
    {
        $id = (int) ($post['pl_ct_id'] ?? 0);
        if ($id <= 0) {
            return false;
        }

        return CustomEventTypes::delete($id);
    }
}
