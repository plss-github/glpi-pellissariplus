<?php

/** Controller da tela de Configuração do plugin. */

namespace GlpiPlugin\Pellissariplus\Application;

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Pellissariplus\CustomEventTypes;
use GlpiPlugin\Pellissariplus\EventProvider;
use GlpiPlugin\Pellissariplus\ReservationView;
use GlpiPlugin\Pellissariplus\Settings;
use GlpiPlugin\Pellissariplus\Share;
use Session;

final class ConfigController
{
    /**
     * Seção ativa, validada contra as conhecidas. Vazia = a aba Geral.
     *
     * @param array<string, mixed> $get
     */
    public static function resolveSection(array $get): string
    {
        return match ($get['section'] ?? '') {
            'reservations' => 'reservations',
            default        => '',
        };
    }

    /** Renderiza a tela de configuração: pega o view-model e delega ao Twig. */
    public static function render(string $section): void
    {
        TemplateRenderer::getInstance()->display(
            '@pellissariplus/config.html.twig',
            self::viewModel($section)
        );
    }

    /**
     * View-model da tela de configuração.
     *
     * @return array<string, mixed>
     */
    public static function viewModel(string $section): array
    {
        return [
            'section'       => $section,
            'settings'      => Settings::getAll(),
            'level_labels'  => Share::getLevelLabels(),
            'mode_labels'   => Settings::getModeLabels(),
            'types'         => EventProvider::getAvailableTypesForAdmin(),

            'custom_types'  => $section === '' ? CustomEventTypes::getAll() : [],
            'icon_choices'  => CustomEventTypes::ICON_CHOICES,
            'default_type_icon'  => CustomEventTypes::DEFAULT_ICON,
            'default_type_color' => CustomEventTypes::DEFAULT_COLOR,
            'reservation_types' => ReservationView::getReservableTypesForAdmin(),
            'reservation_report_user_ids'  => Settings::getReservationReportUserIds(),
            'reservation_report_group_ids' => Settings::getReservationReportGroupIds(),
            'csrf'          => Session::getNewCSRFToken(),
        ];
    }
}
