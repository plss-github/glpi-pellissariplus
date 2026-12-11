<?php

/** Controller da tela de compartilhamentos de agenda. */

namespace GlpiPlugin\Pellissariplus\Application;

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Pellissariplus\EventProvider;
use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Settings;
use GlpiPlugin\Pellissariplus\Share;
use Session;

final class ShareController
{
    /** Renderiza a tela de compartilhamentos: pega o view-model e delega ao Twig. */
    public static function render(): void
    {
        TemplateRenderer::getInstance()->display(
            '@pellissariplus/shares.html.twig',
            self::viewModel()
        );
    }

    /**
     * View-model dos compartilhamentos.
     *
     * @return array<string, mixed>
     */
    public static function viewModel(): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $me = (int) Session::getLoginUserID();

        $as_owner   = Share::getForOwner($me);
        $as_grantee = Share::getForGrantee($me);

        return [
            'root_doc'    => $CFG_GLPI['root_doc'],
            'pending'     => self::decorate(array_filter(
                $as_owner,
                static fn(array $r) => $r['status'] === Share::STATUS_PENDING
            ), 'users_id_grantee'),
            'granted'     => self::decorate(array_filter(
                $as_owner,
                static fn(array $r) => $r['status'] !== Share::STATUS_PENDING
            ), 'users_id_grantee'),
            'received'    => self::decorate($as_grantee, 'users_id_owner'),
            'status_labels' => Share::getStatusLabels(),
            'level_labels'  => Share::getLevelLabels(),
            'can_share'     => Right::has(Right::SHARE_OWN),
            'can_request'   => Right::has(Right::REQUEST_ACCESS)
                               && Settings::isTrue('allow_self_request'),
            'default_level' => Settings::get('default_share_level'),
            'csrf'          => Session::getNewCSRFToken(),
        ];
    }

    /**
     * Acrescenta o nome da contraparte a cada linha de compartilhamento.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private static function decorate(array $rows, string $other_field): array
    {
        $out = [];
        foreach ($rows as $row) {
            $other_id          = (int) $row[$other_field];
            $row['other_id']   = $other_id;
            $row['other_name'] = EventProvider::getUserName($other_id)
                ?: sprintf(__('User #%d', 'pellissariplus'), $other_id);
            $out[] = $row;
        }

        return $out;
    }
}
