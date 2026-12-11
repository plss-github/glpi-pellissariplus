<?php

/** Serviço de domínio dos COMPARTILHAMENTOS de agenda: conceder, pedir, aceitar, recusar, revogar e remover. */

namespace GlpiPlugin\Pellissariplus\Service;

use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Settings;
use GlpiPlugin\Pellissariplus\Share;

final class ShareService
{
    /**
     * Executa UMA ação de compartilhamento em nome do usuário `$me`.
     *
     * @param array<string, mixed> $post
     * @return array{ok: bool, message: string}
     */
    public static function handle(array $post, int $me): array
    {
        $action    = (string) ($post['action'] ?? '');
        $shares_id = (int) ($post['shares_id'] ?? 0);
        $users_id  = (int) ($post['users_id'] ?? 0);
        $level     = (string) ($post['level'] ?? Settings::get('default_share_level'));

        $ok      = false;
        $message = '';

        switch ($action) {
            case 'grant':
                if (!Right::has(Right::SHARE_OWN)) {
                    break;
                }
                $ok      = Share::grant($me, $users_id, $level);
                $message = $ok
                    ? __('Access granted.', 'pellissariplus')
                    : __('Could not grant access.', 'pellissariplus');
                break;

            case 'request':
                if (!Right::has(Right::REQUEST_ACCESS) || !Settings::isTrue('allow_self_request')) {
                    break;
                }

                $ok      = Share::request($users_id, $me, $level);
                $message = $ok
                    ? __('Request sent. It takes effect when the person accepts it.', 'pellissariplus')
                    : __('Could not send the request.', 'pellissariplus');
                break;

            case 'accept':
                $ok      = Share::decide($shares_id, Share::STATUS_ACCEPTED, $me);
                $message = $ok
                    ? __('Request accepted.', 'pellissariplus')
                    : __('Could not accept the request.', 'pellissariplus');
                break;

            case 'refuse':
                $ok      = Share::decide($shares_id, Share::STATUS_REFUSED, $me);
                $message = $ok
                    ? __('Request refused.', 'pellissariplus')
                    : __('Could not refuse the request.', 'pellissariplus');
                break;

            case 'revoke':
                $ok      = Share::decide($shares_id, Share::STATUS_REVOKED, $me);
                $message = $ok
                    ? __('Access revoked.', 'pellissariplus')
                    : __('Could not revoke access.', 'pellissariplus');
                break;

            case 'delete':
                $ok      = Share::remove($shares_id, $me);
                $message = $ok
                    ? __('Share removed.', 'pellissariplus')
                    : __('Could not remove the share.', 'pellissariplus');
                break;

            default:
                $message = __('Unknown action.', 'pellissariplus');
        }

        if ($message === '') {
            $message = __('You are not allowed to perform this action.', 'pellissariplus');
        }

        return ['ok' => $ok, 'message' => $message];
    }
}
