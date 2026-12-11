<?php

/** Serviço de domínio do fluxo de validação de Bases de Conhecimento. */

namespace GlpiPlugin\Pellissariplus\Service;

use KnowbaseItem;
use NotificationEvent;
use Session;
use GlpiPlugin\Pellissariplus\KbApproval;
use GlpiPlugin\Pellissariplus\KbProposalItem;

final class KbApprovalService
{
    /**
     * Registra uma proposta de alteração pendente para uma base e notifica os aprovadores.
     * Chamado pelo hook pre_item_update quando um não-aprovador edita uma base com aprovadores.
     */
    public static function propose(
        int $knowbaseitems_id,
        int $users_id,
        string $prev_name,
        string $prev_answer,
        string $proposed_name,
        string $proposed_answer
    ): int {
        global $DB;

        if (!$DB->tableExists(KbApproval::TABLE_PROPOSALS)) {
            return 0;
        }

        $DB->insert(KbApproval::TABLE_PROPOSALS, [
            'knowbaseitems_id' => $knowbaseitems_id,
            'users_id'         => $users_id,
            'status'           => KbApproval::STATUS_PENDING,
            'kind'             => KbApproval::KIND_CONTENT,
            'prev_name'        => $prev_name,
            'prev_answer'      => $prev_answer,
            'proposed_name'    => $proposed_name,
            'proposed_answer'  => $proposed_answer,
            'date_creation'    => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);

        $id = (int) $DB->insertId();
        if ($id > 0) {
            self::raise('kb_proposed', $id);
        }

        return $id;
    }

    /**
     * Registra uma proposta de alteração de ALVO (adicionar/remover público-alvo) e notifica os aprovadores.
     * Chamado pelos hooks pre_item_add / pre_item_purge das classes de visibilidade da base.
     */
    public static function proposeTarget(
        int $knowbaseitems_id,
        int $users_id,
        string $target_itemtype,
        int $target_items_id,
        string $action,
        string $label,
        array $extra = []
    ): int {
        global $DB;

        if (!$DB->tableExists(KbApproval::TABLE_PROPOSALS)) {
            return 0;
        }

        $DB->insert(KbApproval::TABLE_PROPOSALS, [
            'knowbaseitems_id' => $knowbaseitems_id,
            'users_id'         => $users_id,
            'status'           => KbApproval::STATUS_PENDING,
            'kind'             => KbApproval::KIND_TARGET,
            'target_itemtype'  => $target_itemtype,
            'target_items_id'  => $target_items_id,
            'target_action'    => $action,
            'target_label'     => mb_substr($label, 0, 255),
            'target_extra'     => $extra === [] ? null : json_encode($extra),
            'date_creation'    => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);

        $id = (int) $DB->insertId();
        if ($id > 0) {
            self::raise('kb_proposed', $id);
        }

        return $id;
    }

    /** Aprova uma proposta de alvo: aplica a adição/remoção no público-alvo da base. */
    public static function approveTarget(int $proposal_id, int $approver_id): bool
    {
        global $DB;

        $proposal = KbApproval::getProposal($proposal_id);
        if (
            $proposal === null
            || (string) $proposal['kind'] !== KbApproval::KIND_TARGET
            || (int) $proposal['status'] !== KbApproval::STATUS_PENDING
        ) {
            return false;
        }

        $kb_id = (int) $proposal['knowbaseitems_id'];
        if (!KbApproval::isApprover($kb_id, $approver_id)) {
            return false;
        }

        $itemtype = (string) $proposal['target_itemtype'];
        $fk       = KbApproval::targetTypes()[$itemtype] ?? null;
        $items_id = (int) $proposal['target_items_id'];
        if ($fk === null || !class_exists($itemtype)) {
            return false;
        }

        $extra = [];
        if (!empty($proposal['target_extra'])) {
            $decoded = json_decode((string) $proposal['target_extra'], true);
            if (is_array($decoded)) {
                $extra = $decoded;
            }
        }
        $is_entity   = $itemtype === \Entity_KnowbaseItem::class;
        $no_restrict = $is_entity && !empty($extra['no_entity_restriction']);

        $rel = new $itemtype();
        KbApproval::$suspendTargetGuard = true;
        try {
            if ((string) $proposal['target_action'] === KbApproval::TARGET_ADD) {
                $payload = ['knowbaseitems_id' => $kb_id, $fk => $items_id];
                if (isset($extra['is_recursive'])) {
                    $payload['is_recursive'] = (int) $extra['is_recursive'];
                }
                if ($is_entity && $no_restrict) {
                    $payload['entities_id']           = 'NULL';
                    $payload['no_entity_restriction'] = 1;
                }
                $rel->add($payload);
            } else {
                // Remoção: encontra a linha de visibilidade e apaga.
                $where = ['knowbaseitems_id' => $kb_id];
                if ($is_entity && $no_restrict) {
                    $where[$fk] = null;
                } else {
                    $where[$fk] = $items_id;
                }
                $existing = $DB->request([
                    'FROM'  => $rel->getTable(),
                    'WHERE' => $where,
                    'LIMIT' => 1,
                ])->current();
                if ($existing) {
                    $rel->delete(['id' => (int) $existing['id']], true);
                }
            }
        } finally {
            KbApproval::$suspendTargetGuard = false;
        }

        $DB->update(KbApproval::TABLE_PROPOSALS, [
            'status'            => KbApproval::STATUS_APPROVED,
            'users_id_decision' => $approver_id,
            'date_decision'     => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ], ['id' => $proposal_id]);

        self::raise('kb_decided', $proposal_id);
        return true;
    }

    /** Rejeita uma proposta de alvo com uma devolutiva. O público-alvo da base não muda. */
    public static function rejectTarget(int $proposal_id, int $approver_id, string $comment): bool
    {
        global $DB;

        $proposal = KbApproval::getProposal($proposal_id);
        if (
            $proposal === null
            || (string) $proposal['kind'] !== KbApproval::KIND_TARGET
            || (int) $proposal['status'] !== KbApproval::STATUS_PENDING
        ) {
            return false;
        }

        if (!KbApproval::isApprover((int) $proposal['knowbaseitems_id'], $approver_id)) {
            return false;
        }

        $DB->update(KbApproval::TABLE_PROPOSALS, [
            'status'            => KbApproval::STATUS_REJECTED,
            'users_id_decision' => $approver_id,
            'decision_comment'  => mb_substr(trim($comment), 0, 65000),
            'date_decision'     => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ], ['id' => $proposal_id]);

        self::raise('kb_decided', $proposal_id);
        return true;
    }

    /** Aprova uma proposta: aplica o conteúdo à base (nova versão) e avisa o autor da alteração. */
    public static function approve(int $proposal_id, int $approver_id): bool
    {
        global $DB;

        $proposal = KbApproval::getProposal($proposal_id);
        if ($proposal === null || (int) $proposal['status'] !== KbApproval::STATUS_PENDING) {
            return false;
        }

        $kb_id = (int) $proposal['knowbaseitems_id'];
        if (!KbApproval::isApprover($kb_id, $approver_id)) {
            return false;
        }

        $kb = new KnowbaseItem();
        if (!$kb->getFromDB($kb_id)) {
            return false;
        }

        $kb->update([
            'id'     => $kb_id,
            'name'   => (string) $proposal['proposed_name'],
            'answer' => (string) $proposal['proposed_answer'],
        ]);

        $DB->update(KbApproval::TABLE_PROPOSALS, [
            'status'            => KbApproval::STATUS_APPROVED,
            'users_id_decision' => $approver_id,
            'date_decision'     => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ], ['id' => $proposal_id]);

        self::raise('kb_decided', $proposal_id);
        return true;
    }

    /** Rejeita uma proposta com uma devolutiva e avisa o autor da alteração. A base não muda. */
    public static function reject(int $proposal_id, int $approver_id, string $comment): bool
    {
        global $DB;

        $proposal = KbApproval::getProposal($proposal_id);
        if ($proposal === null || (int) $proposal['status'] !== KbApproval::STATUS_PENDING) {
            return false;
        }

        if (!KbApproval::isApprover((int) $proposal['knowbaseitems_id'], $approver_id)) {
            return false;
        }

        $DB->update(KbApproval::TABLE_PROPOSALS, [
            'status'            => KbApproval::STATUS_REJECTED,
            'users_id_decision' => $approver_id,
            'decision_comment'  => mb_substr(trim($comment), 0, 65000),
            'date_decision'     => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ], ['id' => $proposal_id]);

        self::raise('kb_decided', $proposal_id);
        return true;
    }

    /**
     * Define os aprovadores de uma base (substitui a lista inteira).
     *
     * @param array<int, int|string> $user_ids
     * @param array<int, int|string> $group_ids
     */
    public static function saveApprovers(int $knowbaseitems_id, array $user_ids, array $group_ids): void
    {
        global $DB;

        if ($knowbaseitems_id <= 0 || !$DB->tableExists(KbApproval::TABLE_APPROVERS)) {
            return;
        }

        $DB->delete(KbApproval::TABLE_APPROVERS, ['knowbaseitems_id' => $knowbaseitems_id]);
        KbApproval::clearApproversCache();

        $users  = array_unique(array_filter(array_map('intval', $user_ids), static fn($id) => $id > 0));
        $groups = array_unique(array_filter(array_map('intval', $group_ids), static fn($id) => $id > 0));

        foreach ($users as $uid) {
            $DB->insert(KbApproval::TABLE_APPROVERS, [
                'knowbaseitems_id' => $knowbaseitems_id,
                'users_id'         => $uid,
                'groups_id'        => 0,
            ]);
        }
        foreach ($groups as $gid) {
            $DB->insert(KbApproval::TABLE_APPROVERS, [
                'knowbaseitems_id' => $knowbaseitems_id,
                'users_id'         => 0,
                'groups_id'        => $gid,
            ]);
        }
    }

    private static function raise(string $event, int $proposal_id): void
    {
        $proposal = KbApproval::getProposal($proposal_id);
        if ($proposal === null) {
            return;
        }

        $item = new KbProposalItem();
        $item->fields = $proposal;
        NotificationEvent::raiseEvent($event, $item);
    }
}
