<?php

/** Ações do fluxo de validação de bases de conhecimento (aprovar, rejeitar, definir aprovadores). */

use GlpiPlugin\Pellissariplus\KbApproval;
use GlpiPlugin\Pellissariplus\Service\KbApprovalService;

Session::checkRight(KnowbaseItem::$rightname, READ);

$action = (string) ($_POST['_action'] ?? '');
$kb_id  = (int) ($_POST['knowbaseitems_id'] ?? 0);

if ($action === 'save_approvers') {
    if (!KbApproval::canManage()) {
        Session::addMessageAfterRedirect(htmlescape(__('You are not allowed to decide this change.', 'pellissariplus')), false, ERROR);
        Html::back();
        return;
    }
    $kb = new KnowbaseItem();
    if ($kb_id <= 0 || !$kb->getFromDB($kb_id) || !$kb->canUpdateItem()) {
        Session::addMessageAfterRedirect(htmlescape(__('You are not allowed to decide this change.', 'pellissariplus')), false, ERROR);
        Html::back();
        return;
    }
    $users  = $_POST['approver_users'] ?? [];
    $groups = $_POST['approver_groups'] ?? [];
    KbApprovalService::saveApprovers(
        $kb_id,
        is_array($users) ? $users : [$users],
        is_array($groups) ? $groups : [$groups]
    );
    Session::addMessageAfterRedirect(htmlescape(__('Approvers saved.', 'pellissariplus')), false, INFO);
    Html::back();
    return;
}

$me          = (int) Session::getLoginUserID();
$proposal_id = (int) ($_POST['proposal_id'] ?? 0);

if ($action === 'approve') {
    if (KbApprovalService::approve($proposal_id, $me)) {
        Session::addMessageAfterRedirect(htmlescape(__('Change approved and published.', 'pellissariplus')), false, INFO);
    } else {
        Session::addMessageAfterRedirect(htmlescape(__('You are not allowed to decide this change.', 'pellissariplus')), false, ERROR);
    }
    Html::back();
    return;
}

if ($action === 'reject' || $action === 'reject_target') {
    $comment = trim((string) ($_POST['comment'] ?? ''));
    if ($comment === '') {
        Session::addMessageAfterRedirect(htmlescape(__('Please provide feedback before rejecting.', 'pellissariplus')), false, ERROR);
        Html::back();
        return;
    }
}

if ($action === 'reject') {
    if (KbApprovalService::reject($proposal_id, $me, (string) ($_POST['comment'] ?? ''))) {
        Session::addMessageAfterRedirect(htmlescape(__('Change rejected; the author was notified.', 'pellissariplus')), false, INFO);
    } else {
        Session::addMessageAfterRedirect(htmlescape(__('You are not allowed to decide this change.', 'pellissariplus')), false, ERROR);
    }
    Html::back();
    return;
}

if ($action === 'approve_target') {
    if (KbApprovalService::approveTarget($proposal_id, $me)) {
        Session::addMessageAfterRedirect(htmlescape(__('Target change approved and applied.', 'pellissariplus')), false, INFO);
    } else {
        Session::addMessageAfterRedirect(htmlescape(__('You are not allowed to decide this change.', 'pellissariplus')), false, ERROR);
    }
    Html::back();
    return;
}

if ($action === 'reject_target') {
    if (KbApprovalService::rejectTarget($proposal_id, $me, (string) ($_POST['comment'] ?? ''))) {
        Session::addMessageAfterRedirect(htmlescape(__('Target change rejected; the author was notified.', 'pellissariplus')), false, INFO);
    } else {
        Session::addMessageAfterRedirect(htmlescape(__('You are not allowed to decide this change.', 'pellissariplus')), false, ERROR);
    }
    Html::back();
    return;
}

Html::back();
