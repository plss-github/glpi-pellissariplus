<?php

/** View-model e renderização da aba de Aprovação numa Base de Conhecimento. */

namespace GlpiPlugin\Pellissariplus\Application;

use Glpi\Application\View\TemplateRenderer;
use Glpi\RichText\RichText;
use Group;
use Session;
use User;
use GlpiPlugin\Pellissariplus\KbApproval;

final class KbApprovalController
{
    public static function renderTab(int $knowbaseitems_id): void
    {
        TemplateRenderer::getInstance()->display(
            '@pellissariplus/kb_approval_tab.html.twig',
            self::viewModel($knowbaseitems_id)
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function viewModel(int $knowbaseitems_id): array
    {
        $approvers   = KbApproval::getApprovers($knowbaseitems_id);
        $can_manage  = KbApproval::canManage();
        $me          = (int) Session::getLoginUserID();
        $is_approver = KbApproval::isApprover($knowbaseitems_id, $me);

        $pending = KbApproval::getPendingProposal($knowbaseitems_id);
        $pending_vm = null;
        if ($pending !== null) {
            $name_changed   = trim((string) $pending['prev_name'])   !== trim((string) $pending['proposed_name']);
            $answer_changed = trim((string) $pending['prev_answer']) !== trim((string) $pending['proposed_answer']);

            $changed_fields = [];
            if ($name_changed) {
                $changed_fields[] = __('Title', 'pellissariplus');
            }
            if ($answer_changed) {
                $changed_fields[] = __('Description', 'pellissariplus');
            }

            $pending_vm = [
                'id'              => (int) $pending['id'],
                'author'          => self::userName((int) $pending['users_id']),
                'date_creation'   => (string) $pending['date_creation'],
                'prev_name'       => (string) $pending['prev_name'],
                'proposed_name'   => (string) $pending['proposed_name'],
                'prev_answer'     => RichText::getSafeHtml((string) $pending['prev_answer']),
                'proposed_answer' => RichText::getSafeHtml((string) $pending['proposed_answer']),
                'name_changed'    => $name_changed,
                'answer_changed'  => $answer_changed,
                'changed_fields'  => $changed_fields,
            ];
        }

        $pending_targets = [];
        foreach (KbApproval::getPendingTargets($knowbaseitems_id) as $row) {
            $pending_targets[] = [
                'id'            => (int) $row['id'],
                'author'        => self::userName((int) $row['users_id']),
                'date_creation' => (string) $row['date_creation'],
                'is_add'        => (string) $row['target_action'] === KbApproval::TARGET_ADD,
                'label'         => (string) $row['target_label'],
            ];
        }

        // Histórico de decisões no datatable padrão do GLPI (paginação + "linhas / página"
        // pela preferência glpilist_limit, como o Histórico nativo).
        $start         = max(0, (int) ($_GET['start'] ?? 0));
        $limit         = max(1, (int) ($_SESSION['glpilist_limit'] ?? 15));
        $history_total = KbApproval::countHistory($knowbaseitems_id);
        $history       = [];
        foreach (KbApproval::getHistory($knowbaseitems_id, $start, $limit) as $row) {
            if ((string) ($row['kind'] ?? KbApproval::KIND_CONTENT) === KbApproval::KIND_TARGET) {
                $is_add = (string) $row['target_action'] === KbApproval::TARGET_ADD;
                $what = ($is_add ? __('Add target', 'pellissariplus') : __('Remove target', 'pellissariplus'))
                    . ' — ' . (string) $row['target_label'];
            } else {
                $what = __('Content change', 'pellissariplus');
            }
            $approved  = (int) $row['status'] === KbApproval::STATUS_APPROVED;
            $history[] = [
                'what'     => $what,
                'author'   => self::userName((int) $row['users_id']),
                'decision' => $approved
                    ? '<span class="badge bg-green-lt"><i class="ti ti-check me-1"></i>' . htmlescape(__('Approved', 'pellissariplus')) . '</span>'
                    : '<span class="badge bg-red-lt"><i class="ti ti-x me-1"></i>' . htmlescape(__('Rejected', 'pellissariplus')) . '</span>',
                'decider'  => self::userName((int) $row['users_id_decision']),
                'comment'  => (string) $row['decision_comment'],
                'date'     => \Html::convDateTime((string) $row['date_decision']),
            ];
        }

        return [
            'kb_id'          => $knowbaseitems_id,
            'can_manage'     => $can_manage,
            'is_approver'    => $is_approver,
            'approver_users' => array_map(static fn($id) => ['id' => $id, 'name' => self::userName($id)], $approvers['users']),
            'approver_groups' => array_map(static fn($id) => ['id' => $id, 'name' => self::groupName($id)], $approvers['groups']),
            'approver_user_ids'  => $approvers['users'],
            'approver_group_ids' => $approvers['groups'],
            'pending'         => $pending_vm,
            'pending_targets' => $pending_targets,
            'history'         => $history,
            'history_table'   => [
                'is_tab'          => true,
                'nofilter'        => true,
                'nosort'          => true,
                'start'           => $start,
                'limit'           => $limit,
                'total_number'    => $history_total,
                'filtered_number' => $history_total,
                'href'            => \KnowbaseItem::getFormURLWithID($knowbaseitems_id),
                'columns'         => [
                    'what'     => __('Change', 'pellissariplus'),
                    'author'   => __('Author', 'pellissariplus'),
                    'decision' => __('Decision', 'pellissariplus'),
                    'decider'  => __('By', 'pellissariplus'),
                    'comment'  => __('Feedback', 'pellissariplus'),
                    'date'     => __('Date', 'pellissariplus'),
                ],
                'formatters'      => ['decision' => 'raw_html'],
                'entries'         => $history,
            ],
            'post_url'       => ($GLOBALS['CFG_GLPI']['root_doc'] ?? '') . '/plugins/pellissariplus/front/kb_approval.php',
            'csrf'           => Session::getNewCSRFToken(),
        ];
    }

    private static function userName(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        $u = new User();
        return $u->getFromDB($id) ? $u->getFriendlyName() : ('#' . $id);
    }

    private static function groupName(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        $g = new Group();
        return $g->getFromDB($id) ? (string) $g->fields['completename'] : ('#' . $id);
    }
}
