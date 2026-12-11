<?php

/** Casca de CommonDBTM para o sistema de notificação do GLPI apontar numa proposta de alteração de base (ver NotificationTargetKbProposal). */

namespace GlpiPlugin\Pellissariplus;

use CommonDBTM;

final class KbProposalItem extends CommonDBTM
{
    public static function getTable($classname = null): string
    {
        return KbApproval::TABLE_PROPOSALS;
    }

    public static function getTypeName($nb = 0)
    {
        return __('Knowledge base change', 'pellissariplus');
    }
}
