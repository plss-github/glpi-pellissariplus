<?php

/** Aba "Níveis de serviço" do chamado: linha do tempo das mudanças de SLA. */

namespace GlpiPlugin\Pellissariplus;

use CommonGLPI;
use GlpiPlugin\Pellissariplus\Application\SlaTimelineController;
use GlpiPlugin\Pellissariplus\Service\SlaService;
use Ticket;

class SlaTimeline extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return __('Service levels', 'pellissariplus');
    }

    public static function getIcon()
    {
        return 'ti ti-alarm';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (
            !($item instanceof Ticket) || $item->isNewItem() || !SlaService::isEnabled()
            || \Session::getCurrentInterface() !== 'central'
        ) {
            return '';
        }

        $count = 0;
        if ($_SESSION['glpishow_count_on_tabs'] ?? false) {
            $count = SlaService::getEvents((int) $item->getID(), 0, 0)['count'];
        }
        return self::createTabEntry(self::getTypeName(), $count, Ticket::class, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (
            !($item instanceof Ticket) || !SlaService::isEnabled()
            || \Session::getCurrentInterface() !== 'central' || !$item->canViewItem()
        ) {
            return false;
        }
        SlaTimelineController::render($item);
        return true;
    }
}
