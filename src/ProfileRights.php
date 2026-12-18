<?php

/** Aba de direitos do plugin em Administração > Perfis. */

namespace GlpiPlugin\Pellissariplus;

use CommonGLPI;
use Profile;
use Session;

class ProfileRights extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return __('Pellissari Plus', 'pellissariplus');
    }

    public static function getIcon()
    {
        return 'ti ti-calendar-week';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Profile) {
            return self::createTabEntry(self::getTypeName());
        }

        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!($item instanceof Profile)) {
            return false;
        }

        $field        = Right::NAME;
        $current      = (int) ($item->fields[$field] ?? 0);
        $rights       = Right::getFilteredForFeatures();
        $descriptions = Right::getDescriptions();
        $canedit      = Session::haveRight('profile', CREATE)
            || Session::haveRight('profile', UPDATE)
            || Session::haveRight('profile', PURGE);

        if ($canedit) {
            echo '<form method="post" action="' . htmlescape(\Profile::getFormURL()) . '" data-track-changes="true">';
            echo '<input type="hidden" name="id" value="' . (int) $item->getID() . '">';
            echo '<input type="hidden" name="_glpi_csrf_token" value="' . htmlescape(Session::getNewCSRFToken()) . '">';
        }

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title d-flex align-items-center gap-2">'
            . '<i class="' . htmlescape(self::getIcon()) . ' text-primary"></i>'
            . htmlescape(__('Pellissari Plus permissions', 'pellissariplus'))
            . '</h3></div>';
        echo '<div class="table-responsive"><table class="table table-hover card-table align-middle mb-0">';
        echo '<thead><tr>'
            . '<th style="width:4rem" class="text-center">' . htmlescape(__('Allow', 'pellissariplus')) . '</th>'
            . '<th>' . htmlescape(__('Permission', 'pellissariplus')) . '</th>'
            . '</tr></thead><tbody>';

        foreach ($rights as $bit => $label) {
            $bit     = (int) $bit;
            $checked = ($current & $bit) === $bit;
            $input   = '_' . $field . '[' . $bit . '_0]';
            $cb_id   = 'pl_right_' . $bit;
            $desc    = $descriptions[$bit] ?? '';

            echo '<tr>';
            echo '<td class="text-center">';
            // input oculto garante o envio de 0 quando a caixa fica desmarcada
            echo '<input type="hidden" name="' . htmlescape($input) . '" value="0">';
            echo '<label class="form-check form-switch form-check-single m-0 d-inline-flex justify-content-center">';
            echo '<input type="checkbox" class="form-check-input" id="' . htmlescape($cb_id) . '"'
                . ' name="' . htmlescape($input) . '" value="1"'
                . ($checked ? ' checked' : '')
                . ($canedit ? '' : ' disabled')
                . '>';
            echo '</label>';
            echo '</td>';
            echo '<td>';
            echo '<label for="' . htmlescape($cb_id) . '" class="fw-semibold d-block mb-0" style="cursor:pointer">'
                . htmlescape((string) $label) . '</label>';
            if ($desc !== '') {
                echo '<div class="text-secondary small">' . htmlescape($desc) . '</div>';
            }
            echo '</td>';
            echo '</tr>';
        }

        echo '</tbody></table></div>';

        if ($canedit) {
            echo '<div class="card-footer d-flex flex-row-reverse">';
            echo '<button type="submit" name="update" value="1" class="btn btn-primary">'
                . '<i class="ti ti-device-floppy me-1"></i>' . htmlescape(_x('button', 'Save'))
                . '</button>';
            echo '</div>';
        }

        echo '</div>';

        if ($canedit) {
            echo '</form>';
        }

        echo '<p class="text-muted mt-2 mb-0 small">'
            . htmlescape(__(
                'Someone else schedule can also be granted individually, with the owner approval, under Pellissari Plus > Shares. That path does not depend on the rights above, except for "Use Pellissari Plus".',
                'pellissariplus'
            ))
            . '</p>';

        return true;
    }
}
