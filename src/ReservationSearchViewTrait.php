<?php

namespace GlpiPlugin\Pellissariplus;

use CommonDBTM;
use Reservation;

/**
 * Corpo de ReservationSearchView. A classe é declarada em ReservationSearchView.php conforme a versão do GLPI
 * (ver Support\Compat): só as propriedades tipadas mudam entre 11 e 12.
 */
trait ReservationSearchViewTrait
{
    public static function getTable($classname = null): string
    {
        return Reservation::getTable();
    }

    public static function getTypeName($nb = 0): string
    {
        return __('Reservation report', 'pellissariplus');
    }

    public static function canView(): bool
    {
        return Settings::canViewReservationReport();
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
            . '/plugins/pellissariplus/front/reservation_report.php';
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
            'field'         => 'begin',
            'name'          => __('Start', 'pellissariplus'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        $opts[] = [
            'id'            => 3,
            'table'         => self::getTable(),
            'field'         => 'end',
            'name'          => __('End', 'pellissariplus'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];

        $opts[] = [
            'id'            => 4,
            'table'         => self::getTable(),
            'field'         => 'comment',
            'name'          => __('Justification', 'pellissariplus'),
            'datatype'      => 'text',
            'massiveaction' => false,
        ];

        $opts[] = [
            'id'            => 5,
            'table'         => 'glpi_users',
            'field'         => 'name',
            'name'          => __('Reserved by', 'pellissariplus'),
            'datatype'      => 'dropdown',
            'joinparams'    => [
                'jointype'  => 'standard',
                'linkfield' => 'users_id',
            ],
            'massiveaction' => false,
        ];

        $opts[] = [
            'id'            => 6,
            'table'         => 'glpi_reservationitems',
            'field'         => 'itemtype',
            'name'          => __('Asset type', 'pellissariplus'),
            'datatype'      => 'specific',
            'joinparams'    => [
                'jointype'  => 'standard',
                'linkfield' => 'reservationitems_id',
            ],
            'massiveaction' => false,
        ];

        return $opts;
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = []): string
    {
        if ($field === 'itemtype') {
            $itemtype = is_array($values) ? ($values['itemtype'] ?? '') : $values;
            if ($itemtype !== '' && class_exists($itemtype)) {
                return htmlescape($itemtype::getTypeName(1));
            }
            return htmlescape((string) $itemtype);
        }

        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = []): string
    {
        if ($field === 'itemtype') {

            /** @var \DBmysql $DB */
            global $DB;
            $elements = [];
            foreach ($DB->request(['SELECT' => 'itemtype', 'DISTINCT' => true, 'FROM' => 'glpi_reservationitems']) as $row) {
                $it = $row['itemtype'];
                $elements[$it] = class_exists($it) ? $it::getTypeName(2) : $it;
            }
            asort($elements);

            return \Dropdown::showFromArray($name, $elements, [
                'value'               => $values,
                'display'             => false,
                'display_emptychoice' => true,
            ]);
        }

        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }
}
