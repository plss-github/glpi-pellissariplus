<?php

/** Correção do comportamento de aprovações (validações ITIL) com limiar parcial. */

namespace GlpiPlugin\Pellissariplus\Service;

use CommonDBTM;
use CommonITILValidation;

final class ApprovalService
{
    /**
     * Quando uma validação é respondida e a ETAPA dela já fica decidida pelo
     * limiar (ex.: percentual mínimo de 1%), as demais validações da mesma etapa
     * continuam nativamente em "aguardando aprovação". Este método propaga a
     * decisão da etapa para essas pendentes, para que não fiquem travadas.
     */
    public static function mirrorStepDecision(CommonDBTM $validation): void
    {
        global $DB;

        if (!($validation instanceof CommonITILValidation)) {
            return;
        }

        $answered = (int) ($validation->fields['status'] ?? 0);
        if ($answered !== CommonITILValidation::ACCEPTED && $answered !== CommonITILValidation::REFUSED) {
            return;
        }

        $step_id = (int) ($validation->fields['itils_validationsteps_id'] ?? 0);
        if ($step_id <= 0) {
            return;
        }

        $step_class = $validation::getValidationStepClassName();
        if ($step_class === null) {
            return;
        }

        $step = new $step_class();
        if (!$step->getFromDB($step_id)) {
            return;
        }

        $step_status = (int) $step->getStatus();
        if ($step_status !== CommonITILValidation::ACCEPTED && $step_status !== CommonITILValidation::REFUSED) {
            return;
        }

        $table      = $validation::getTable();
        $current_id = (int) ($validation->fields['id'] ?? 0);
        $note       = __('Automatically closed: the approval step was already decided (minimum threshold reached).', 'pellissariplus');
        $now        = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');

        $pending = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => $table,
            'WHERE'  => [
                'itils_validationsteps_id' => $step_id,
                'status'                   => CommonITILValidation::WAITING,
            ],
        ]);

        foreach ($pending as $row) {
            $id = (int) $row['id'];
            if ($id === $current_id) {
                continue;
            }

            $DB->update($table, [
                'status'             => $step_status,
                'comment_validation' => $note,
                'validation_date'    => $now,
            ], ['id' => $id]);
        }
    }
}
