<?php

/** Refactory */

namespace GlpiPlugin\Pellissariplus;

final class ReservationReport
{
    public static function canView(): bool
    {
        return ReservationView::canView() && Settings::canViewReservationReport();
    }
}
