<?php

/** Destinatários e dados dos e-mails do fluxo de validação de bases: aprovadores (nova proposta) e autor da alteração (decisão). */

namespace GlpiPlugin\Pellissariplus;

use Glpi\RichText\RichText;
use KnowbaseItem;
use Notification;
use NotificationTarget;
use User;

/** @extends NotificationTarget<KbProposalItem> */
class NotificationTargetKbProposalItem extends NotificationTarget
{
    public const TARGET_APPROVERS = 9801;
    public const TARGET_EDITOR    = 9802;

    public function getEvents()
    {
        return [
            'kb_proposed' => __('Knowledge base change submitted', 'pellissariplus'),
            'kb_decided'  => __('Knowledge base change decided', 'pellissariplus'),
        ];
    }

    public function addAdditionalTargets($event = '')
    {
        $this->addTarget(self::TARGET_APPROVERS, __('Approvers of the knowledge base', 'pellissariplus'));
        $this->addTarget(self::TARGET_EDITOR, __('Author of the change', 'pellissariplus'));
    }

    public function addSpecificTargets($data, $options)
    {
        $proposal = $this->obj;
        $kb_id    = (int) $proposal->getField('knowbaseitems_id');

        if ((int) ($data['items_id'] ?? 0) === self::TARGET_APPROVERS) {
            foreach (KbApproval::getApproverUserIds($kb_id) as $uid) {
                $this->addToRecipientsList(['users_id' => $uid]);
            }
        }

        if ((int) ($data['items_id'] ?? 0) === self::TARGET_EDITOR) {
            $editor_id = (int) $proposal->getField('users_id');
            if ($editor_id > 0) {
                $this->addToRecipientsList(['users_id' => $editor_id]);
            }
        }
    }

    public function addDataForTemplate($event, $options = [])
    {
        $proposal = $this->obj;
        $kb_id    = (int) $proposal->getField('knowbaseitems_id');
        $status   = (int) $proposal->getField('status');

        $kb = new KnowbaseItem();
        $kb_name = $kb->getFromDB($kb_id) ? (string) $kb->fields['name'] : (string) $proposal->getField('proposed_name');

        $editor = new User();
        $editor_name = $editor->getFromDB((int) $proposal->getField('users_id'))
            ? $editor->getFriendlyName()
            : '';

        $decided_label = match ($status) {
            KbApproval::STATUS_APPROVED => __('Approved', 'pellissariplus'),
            KbApproval::STATUS_REJECTED => __('Rejected', 'pellissariplus'),
            default                     => __('Pending', 'pellissariplus'),
        };

        $url = $kb_id > 0 ? $this->getUrlBase() . KnowbaseItem::getFormURLWithID($kb_id) : '';
        $comment = (string) $proposal->getField('decision_comment');

        if ((string) $proposal->getField('kind') === KbApproval::KIND_TARGET) {
            $is_add  = (string) $proposal->getField('target_action') === KbApproval::TARGET_ADD;
            $content = ($is_add ? __('Add target', 'pellissariplus') : __('Remove target', 'pellissariplus'))
                . ' — ' . (string) $proposal->getField('target_label');
        } else {
            $content = RichText::getSafeHtml((string) $proposal->getField('proposed_answer'));
        }

        $this->data['##kbproposal.title##']    = $kb_name;
        $this->data['##kbproposal.author##']   = $editor_name;
        $this->data['##kbproposal.status##']   = $decided_label;
        $this->data['##kbproposal.comment##']  = $comment;
        $this->data['##kbproposal.content##']  = $content;
        $this->data['##kbproposal.url##']      = $url;
    }
}
