<?php

namespace GlpiPlugin\Pellissariplus;

use CommonDBTM;
use Session;

/**
 * Corpo de ReservationAuditSearch. A classe é declarada em ReservationAuditSearch.php conforme a versão do GLPI
 * (ver Support\Compat): só as propriedades tipadas mudam entre 11 e 12.
 */
trait ReservationAuditSearchTrait
{
    public static function getTable($classname = null): string
    {
        return ReservationHistory::getTable();
    }

    public static function getTypeName($nb = 0): string
    {
        return __('Reservation history', 'pellissariplus');
    }

    public static function canView(): bool
    {
        return Settings::canViewReservationHistory();
    }

    public static function canCreate(): bool
    {
        return false;
    }
    public static function canUpdate(): bool
    {
        return false;
    }
    public static function canDelete(): bool
    {
        return false;
    }
    public static function canPurge(): bool
    {
        return false;
    }

    public function canViewItem(): bool
    {
        return self::canView();
    }
    public function canUpdateItem(): bool
    {
        return false;
    }
    public function canDeleteItem(): bool
    {
        return false;
    }

    public static function getSearchURL($full = true): string
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        return ($full ? $CFG_GLPI['root_doc'] : '')
            . '/plugins/pellissariplus/front/reservation_history.php';
    }

    public static function getFormURL($full = true): string
    {
        return '#';
    }

    public function rawSearchOptions(): array
    {
        $opts = [];

        $opts[] = [
            'id'            => 1,
            'table'         => self::getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ];

        $opts[] = [
            'id'            => 2,
            'table'         => self::getTable(),
            'field'         => 'date',
            'name'          => __('When', 'pellissariplus'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        $opts[] = [
            'id'            => 3,
            'table'         => self::getTable(),
            'field'         => 'action',
            'name'          => __('Action', 'pellissariplus'),
            'datatype'      => 'specific',
            'searchtype'    => ['equals', 'notequals'],
            'massiveaction' => false,
        ];

        $opts[] = [
            'id'            => 4,
            'table'         => 'glpi_users',
            'field'         => 'name',
            'name'          => __('Done by', 'pellissariplus'),
            'datatype'      => 'dropdown',
            'joinparams'    => [
                'jointype'  => 'standard',
                'linkfield' => 'users_id_author',
            ],
            'massiveaction' => false,
        ];

        $opts[] = [
            'id'            => 5,
            'table'         => 'glpi_users',
            'field'         => 'name',
            'name'          => __('Reservation owner', 'pellissariplus'),
            'datatype'      => 'dropdown',
            'joinparams'    => [
                'jointype'  => 'standard',
                'linkfield' => 'users_id_owner',
            ],
            'massiveaction' => false,
        ];

        $opts[] = [
            'id'            => 6,
            'table'         => self::getTable(),
            'field'         => 'item_label',
            'name'          => __('Asset', 'pellissariplus'),
            'datatype'      => 'text',
            'massiveaction' => false,
        ];

        $opts[] = [
            'id'            => 7,
            'table'         => self::getTable(),
            'field'         => 'begin',
            'name'          => __('Reservation start', 'pellissariplus'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        $opts[] = [
            'id'            => 8,
            'table'         => self::getTable(),
            'field'         => 'end',
            'name'          => __('Reservation end', 'pellissariplus'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        return $opts;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = []): string
    {
        if ($field === 'action') {
            $action = is_array($values) ? ($values['action'] ?? '') : $values;

            return match ($action) {
                ReservationHistory::ACTION_ADD    => __('Created', 'pellissariplus'),
                ReservationHistory::ACTION_UPDATE => __('Edited', 'pellissariplus'),
                ReservationHistory::ACTION_PURGE  => __('Cancelled', 'pellissariplus'),
                default                           => htmlescape($action),
            };
        }

        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = []): string
    {
        if ($field === 'action') {
            $elements = [
                ReservationHistory::ACTION_ADD    => __('Created', 'pellissariplus'),
                ReservationHistory::ACTION_UPDATE => __('Edited', 'pellissariplus'),
                ReservationHistory::ACTION_PURGE  => __('Cancelled', 'pellissariplus'),
            ];

            return \Dropdown::showFromArray($name, $elements, [
                'value'               => $values,
                'display'             => false,
                'display_emptychoice' => true,
            ]);
        }

        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }
}
