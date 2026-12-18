<?php

/** Rotinas de instalação e desinstalação. */

use GlpiPlugin\Pellissariplus\CustomEventTypes;
use GlpiPlugin\Pellissariplus\EntityConfig;
use GlpiPlugin\Pellissariplus\EventNoteItem;
use GlpiPlugin\Pellissariplus\NotificationTargetEventNoteItem;
use GlpiPlugin\Pellissariplus\EventNotes;
use GlpiPlugin\Pellissariplus\EventTypes;
use GlpiPlugin\Pellissariplus\KanbanPrefs;
use GlpiPlugin\Pellissariplus\KbApproval;
use GlpiPlugin\Pellissariplus\KbProposalItem;
use GlpiPlugin\Pellissariplus\NotificationTargetKbProposalItem;
use GlpiPlugin\Pellissariplus\Service\KbApprovalService;
use GlpiPlugin\Pellissariplus\MeetingGuest;
use GlpiPlugin\Pellissariplus\ReservationBehalf;
use GlpiPlugin\Pellissariplus\ReservationHistory;
use GlpiPlugin\Pellissariplus\ReservationHistoryCron;
use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Settings;
use GlpiPlugin\Pellissariplus\Share;
use GlpiPlugin\Pellissariplus\TaskCategoryConfig;
use GlpiPlugin\Pellissariplus\GroupSla;
use GlpiPlugin\Pellissariplus\Application\SlaPanelController;
use GlpiPlugin\Pellissariplus\Service\SlaService;
use GlpiPlugin\Pellissariplus\TaskCompletionTemplate;
use GlpiPlugin\Pellissariplus\TaskManager;
use GlpiPlugin\Pellissariplus\TaskState;
use GlpiPlugin\Pellissariplus\UserColors;
use GlpiPlugin\Pellissariplus\VisitLink;

/** Instalação. */
function plugin_pellissariplus_install(): bool
{
    /** @var \DBmysql $DB */
    global $DB;

    $migration = new Migration(PLUGIN_PELLISSARIPLUS_VERSION);

    $old_prefix = 'glpi_plugin_refactorytools_';
    $new_prefix = 'glpi_plugin_pellissariplus_';
    $rename_tables = [
        'shares', 'notes', 'kanbanprefs', 'visit_links',
        'meetingguests', 'reservation_history', 'reservation_behalf',
        'entityconfigs', 'taskcategoryconfigs', 'taskcompletiontemplates',
    ];
    foreach ($rename_tables as $suffix) {
        $old_t = $old_prefix . $suffix;
        $new_t = $new_prefix . $suffix;
        if ($DB->tableExists($old_t) && !$DB->tableExists($new_t)) {
            $DB->doQuery("RENAME TABLE `{$old_t}` TO `{$new_t}`");
        }
    }

    $old_ctx = 'plugin:refactorytools';
    $new_ctx = 'plugin:pellissariplus';
    $old_cfg = Config::getConfigurationValues($old_ctx);
    if (!empty($old_cfg)) {
        $new_cfg = Config::getConfigurationValues($new_ctx);
        if (empty($new_cfg)) {
            Config::setConfigurationValues($new_ctx, $old_cfg);
        }
    }

    if ($DB->tableExists('glpi_profilerights')) {
        $DB->update(
            'glpi_profilerights',
            ['name' => 'plugin_pellissariplus_planning'],
            ['name' => 'plugin_refactorytools_planning']
        );
    }

    $old_prefix2 = 'glpi_plugin_refactory_';
    $new_prefix2 = 'glpi_plugin_pellissariplus_';
    $rename_tables2 = [
        'shares', 'notes', 'kanbanprefs', 'visit_links',
        'meetingguests', 'reservation_history', 'reservation_behalf',
        'entityconfigs', 'taskcategoryconfigs', 'taskcompletiontemplates',
    ];
    foreach ($rename_tables2 as $suffix) {
        $old_t2 = $old_prefix2 . $suffix;
        $new_t2 = $new_prefix2 . $suffix;
        if ($DB->tableExists($old_t2) && !$DB->tableExists($new_t2)) {
            $DB->doQuery("RENAME TABLE `{$old_t2}` TO `{$new_t2}`");
        }
    }

    $old_ctx2 = 'plugin:refactory';
    $new_ctx2 = 'plugin:pellissariplus';
    $old_cfg2 = Config::getConfigurationValues($old_ctx2);
    if (!empty($old_cfg2)) {
        $new_cfg2 = Config::getConfigurationValues($new_ctx2);
        if (empty($new_cfg2)) {
            Config::setConfigurationValues($new_ctx2, $old_cfg2);
        }
    }

    if ($DB->tableExists('glpi_profilerights')) {
        $DB->update(
            'glpi_profilerights',
            ['name' => 'plugin_pellissariplus_planning'],
            ['name' => 'plugin_refactory_planning']
        );
    }

    plugin_pellissariplus_migrate_from_planner();

    Share::install($migration);
    EventNotes::install($migration);
    KanbanPrefs::install($migration);
    VisitLink::install($migration);
    MeetingGuest::install($migration);
    ReservationHistory::install($migration);
    ReservationBehalf::install($migration);
    EntityConfig::install($migration);
    CustomEventTypes::install($migration);
    TaskCategoryConfig::install($migration);
    GroupSla::install($migration);
    TaskCompletionTemplate::install($migration);
    TaskState::install($migration);
    KbApproval::install($migration);

    if ($DB->tableExists('glpi_plugin_pellissariplus_tasksequences')) {
        $DB->dropTable('glpi_plugin_pellissariplus_tasksequences');
    }

    $migration->executeMigration();

    if ($DB->tableExists('glpi_crontasks')) {
        $DB->update(
            'glpi_crontasks',
            ['itemtype' => ReservationHistoryCron::class],
            ['itemtype' => 'refactorytools']
        );

        $DB->update(
            'glpi_crontasks',
            ['itemtype' => ReservationHistoryCron::class],
            ['itemtype' => 'refactory']
        );
    }

    CronTask::Register(ReservationHistoryCron::class, 'clearhistory', DAY_TIMESTAMP, [
        'comment' => '',
        'mode'    => CronTask::MODE_INTERNAL,
    ]);

    $mig_flag = 'migration_history_visible_1_0_7_done';
    $mig_done = Config::getConfigurationValues(Settings::CONTEXT, [$mig_flag]);
    if (!isset($mig_done[$mig_flag])) {
        $hist_cfg = Config::getConfigurationValues(Settings::CONTEXT, ['reservation_history_visible_to_all']);
        if (($hist_cfg['reservation_history_visible_to_all'] ?? '') === '0') {
            Config::setConfigurationValues(Settings::CONTEXT, ['reservation_history_visible_to_all' => '1']);
        }
        Config::setConfigurationValues(Settings::CONTEXT, [$mig_flag => '1']);
    }

    UserColors::uninstall();

    if (countElementsInTable('glpi_profilerights', ['name' => Right::NAME]) === 0) {
        ProfileRight::addProfileRights([Right::NAME]);

        foreach (Profile::getSuperAdminProfilesId() as $profiles_id) {
            ProfileRight::updateProfileRights($profiles_id, [Right::NAME => Right::all()]);
        }
    } elseif ($DB->tableExists('glpi_profilerights')) {
        // Upgrade 2.1.0: concede os bits novos (configs de tarefa, aprovadores de KB,
        // relatórios de reserva) aos perfis Super-Admin que já tinham o plugin. Idempotente.
        foreach (Profile::getSuperAdminProfilesId() as $profiles_id) {
            $row = $DB->request([
                'FROM'  => 'glpi_profilerights',
                'WHERE' => ['profiles_id' => $profiles_id, 'name' => Right::NAME],
                'LIMIT' => 1,
            ])->current();
            if (!$row) {
                continue;
            }
            $current = (int) $row['rights'];
            $wanted  = $current | Right::addedIn210();
            if ($wanted !== $current) {
                $DB->update('glpi_profilerights', ['rights' => $wanted], [
                    'profiles_id' => $profiles_id,
                    'name'        => Right::NAME,
                ]);
            }
        }
    }

    $defaults = Settings::getDefaults();
    foreach (['category_internal_id', 'category_travel_id', 'category_meeting_id', 'category_visit_id'] as $key) {
        unset($defaults[$key]);
    }
    $already_set = Config::getConfigurationValues(Settings::CONTEXT, array_keys($defaults));
    Settings::save(array_diff_key($defaults, $already_set));

    plugin_pellissariplus_seed_event_categories();

    plugin_pellissariplus_seed_note_notification();

    plugin_pellissariplus_seed_kb_notifications();

    plugin_pellissariplus_check_reservation_integrity();

    Settings::flushCache();

    return true;
}

/** Só REGISTRA (nunca apaga) reservas cujo itemtype não resolve mais para uma classe existente — ex.: uma Definição de Ativo que virou outro nome ou foi removida. `ReservationItem`/`Reservation` são tabelas do CORE, e nada neste plugin ou no `hook.php` do core as apaga numa atualização; a única forma de uma reserva "sumir" é o itemtype dela parar de existir, o que só quem mexeu na Definição de Ativo pode ter causado — não este plugin. */
function plugin_pellissariplus_check_reservation_integrity(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    if (!$DB->tableExists('glpi_reservationitems')) {
        return;
    }

    $itemtypes = $DB->request([
        'SELECT'   => 'itemtype',
        'DISTINCT' => true,
        'FROM'     => 'glpi_reservationitems',
    ]);

    foreach ($itemtypes as $row) {
        $itemtype = $row['itemtype'];

        if ($itemtype === '' || class_exists($itemtype)) {
            continue;
        }

        $count = countElementsInTable('glpi_reservationitems', ['itemtype' => $itemtype]);

        Toolbox::logInFile(
            'pellissariplus',
            sprintf(
                "%d reservable item(s) and their reservations reference itemtype '%s', which no longer "
                . "resolves to a class (likely a renamed/removed Asset Definition). Nothing was deleted; "
                . "fix the Asset Definition's system name or contact support before it goes unnoticed.\n",
                $count,
                $itemtype
            )
        );
    }
}

/** Ajusta, pelo nome/itemtype antigo, o que outras tabelas do core gravaram quando o plugin se chamava "planner". Idempotente. */
function plugin_pellissariplus_migrate_from_planner(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    if ($DB->fieldExists('glpi_profilerights', 'name')) {
        $DB->update(
            'glpi_profilerights',
            ['name' => Right::NAME],
            ['name' => 'plugin_planner_planning']
        );
    }

    $old_itemtype = 'GlpiPlugin\\Planner\\EventNoteItem';
    $new_itemtype = EventNoteItem::class;

    foreach (['glpi_notifications', 'glpi_notificationtemplates'] as $table) {
        if ($DB->tableExists($table) && $DB->fieldExists($table, 'itemtype')) {
            $DB->update($table, ['itemtype' => $new_itemtype], ['itemtype' => $old_itemtype]);
        }
    }
}

/** Cria o modelo de notificação "nova nota" — sem isto, o administrador precisaria montar o modelo à mão em Configuração > Notificações antes de qualquer e-mail sair. Idempotente: só cria se ainda não existir uma `Notification` para este itemtype+evento (checagem por linha, não por versão — mais simples e sobrevive a uma reinstalação fora de ordem). */
function plugin_pellissariplus_seed_note_notification(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $itemtype = EventNoteItem::class;
    $event    = 'new_note';

    $existing = $DB->request([
        'FROM'  => Notification::getTable(),
        'WHERE' => ['itemtype' => $itemtype, 'event' => $event],
        'LIMIT' => 1,
    ])->current();

    if ($existing) {
        return;
    }

    $template = new NotificationTemplate();
    $templates_id = $template->add([
        'name'     => __('Pellissari Plus: new note', 'pellissariplus'),
        'itemtype' => $itemtype,
    ]);

    if (!$templates_id) {
        return;
    }

    $translation    = new NotificationTemplateTranslation();
    $translation_id = $translation->add([
        'notificationtemplates_id' => $templates_id,

        'language'     => '',
        'subject'      => __('A note was added to your schedule', 'pellissariplus'),
        'content_text' => "##refactorynote.author##\n\n##refactorynote.content_text##\n\n##refactorynote.url##",
        'content_html' => '<p><strong>##refactorynote.author##</strong></p>'
            . '<p>##refactorynote.content##</p>'
            . '<p><a href="##refactorynote.url##">##refactorynote.url##</a></p>',
    ]);

    if (!$translation_id) {
        $template->delete(['id' => $templates_id], true);
        return;
    }

    $notification = new Notification();
    $notifications_id = $notification->add([
        'name'         => __('Pellissari Plus: new note', 'pellissariplus'),
        'itemtype'     => $itemtype,
        'event'        => $event,
        'is_active'    => 1,

        'entities_id'  => 0,
        'is_recursive' => 1,
    ]);

    if (!$notifications_id) {
        return;
    }

    $link = new Notification_NotificationTemplate();
    $link->add([
        'notifications_id'         => $notifications_id,
        'notificationtemplates_id' => $templates_id,
        'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
    ]);

    $DB->insert('glpi_notificationtargets', [
        'items_id'         => NotificationTargetEventNoteItem::TARGET_OWNER,
        'type'             => Notification::USER_TYPE,
        'notifications_id' => $notifications_id,
        'is_exclusion'     => 0,
    ]);
}

/** Cria os modelos de notificação do fluxo de validação de bases: aviso ao(s) aprovador(es) numa nova proposta e devolutiva ao autor quando decidida. Idempotente por itemtype+evento. */
function plugin_pellissariplus_seed_kb_notifications(): void
{
    $itemtype = KbProposalItem::class;

    $events = [
        'kb_proposed' => [
            'name'    => __('Pellissari Plus: knowledge base change submitted', 'pellissariplus'),
            'subject' => __('A knowledge base change is waiting for your approval', 'pellissariplus'),
            'target'  => NotificationTargetKbProposalItem::TARGET_APPROVERS,
            'text'    => "##kbproposal.title##\n##kbproposal.author##\n\n##kbproposal.url##",
            'html'    => '<p><strong>##kbproposal.title##</strong></p>'
                . '<p>##kbproposal.author##</p>'
                . '<p><a href="##kbproposal.url##">##kbproposal.url##</a></p>',
        ],
        'kb_decided' => [
            'name'    => __('Pellissari Plus: knowledge base change decided', 'pellissariplus'),
            'subject' => __('Your knowledge base change was reviewed', 'pellissariplus'),
            'target'  => NotificationTargetKbProposalItem::TARGET_EDITOR,
            'text'    => "##kbproposal.title##\n##kbproposal.status##\n\n##kbproposal.comment##\n\n##kbproposal.url##",
            'html'    => '<p><strong>##kbproposal.title##</strong> — ##kbproposal.status##</p>'
                . '<p>##kbproposal.comment##</p>'
                . '<p><a href="##kbproposal.url##">##kbproposal.url##</a></p>',
        ],
    ];

    foreach ($events as $event => $cfg) {
        plugin_pellissariplus_seed_one_notification($itemtype, $event, $cfg);
    }
}

/**
 * @param array{name: string, subject: string, target: int, text: string, html: string} $cfg
 */
function plugin_pellissariplus_seed_one_notification(string $itemtype, string $event, array $cfg): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $existing = $DB->request([
        'FROM'  => Notification::getTable(),
        'WHERE' => ['itemtype' => $itemtype, 'event' => $event],
        'LIMIT' => 1,
    ])->current();

    if ($existing) {
        return;
    }

    $template = new NotificationTemplate();
    $templates_id = $template->add([
        'name'     => $cfg['name'],
        'itemtype' => $itemtype,
    ]);

    if (!$templates_id) {
        return;
    }

    $translation = new NotificationTemplateTranslation();
    $translation_id = $translation->add([
        'notificationtemplates_id' => $templates_id,
        'language'     => '',
        'subject'      => $cfg['subject'],
        'content_text' => $cfg['text'],
        'content_html' => $cfg['html'],
    ]);

    if (!$translation_id) {
        $template->delete(['id' => $templates_id], true);
        return;
    }

    $notification = new Notification();
    $notifications_id = $notification->add([
        'name'         => $cfg['name'],
        'itemtype'     => $itemtype,
        'event'        => $event,
        'is_active'    => 1,
        'entities_id'  => 0,
        'is_recursive' => 1,
    ]);

    if (!$notifications_id) {
        return;
    }

    $link = new Notification_NotificationTemplate();
    $link->add([
        'notifications_id'         => $notifications_id,
        'notificationtemplates_id' => $templates_id,
        'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
    ]);

    $DB->insert('glpi_notificationtargets', [
        'items_id'         => $cfg['target'],
        'type'             => Notification::USER_TYPE,
        'notifications_id' => $notifications_id,
        'is_exclusion'     => 0,
    ]);
}

/** Desinstalação: remove a tabela, o direito e a configuração. */
function plugin_pellissariplus_uninstall(): bool
{
    global $DB;

    Share::uninstall();
    UserColors::uninstall();
    EventNotes::uninstall();
    KanbanPrefs::uninstall();
    VisitLink::uninstall();
    MeetingGuest::uninstall();
    ReservationHistory::uninstall();
    ReservationBehalf::uninstall();
    EntityConfig::uninstall();
    CustomEventTypes::uninstall();
    TaskCategoryConfig::uninstall();
    GroupSla::uninstall();
    TaskCompletionTemplate::uninstall();
    TaskState::uninstall();
    KbApproval::uninstall();

    if ($DB->tableExists('glpi_plugin_pellissariplus_tasksequences')) {
        $DB->dropTable('glpi_plugin_pellissariplus_tasksequences');
    }

    CronTask::unregister('pellissariplus');
    plugin_pellissariplus_purge_notifications();

    ProfileRight::deleteProfileRights([Right::NAME]);

    Settings::purge();

    return true;
}

/** Remove notificações, modelos, traduções e alvos semeados pelo plugin (itemtypes EventNoteItem e KbProposalItem). */
function plugin_pellissariplus_purge_notifications(): void
{
    /** @var \DBmysql $DB */
    global $DB;

    $itemtypes = [EventNoteItem::class, KbProposalItem::class];

    foreach ($DB->request(['SELECT' => ['id'], 'FROM' => Notification::getTable(), 'WHERE' => ['itemtype' => $itemtypes]]) as $row) {
        $id = (int) $row['id'];
        $DB->delete('glpi_notificationtargets', ['notifications_id' => $id]);
        $DB->delete('glpi_notifications_notificationtemplates', ['notifications_id' => $id]);
        $DB->delete(Notification::getTable(), ['id' => $id]);
    }

    foreach ($DB->request(['SELECT' => ['id'], 'FROM' => NotificationTemplate::getTable(), 'WHERE' => ['itemtype' => $itemtypes]]) as $row) {
        $id = (int) $row['id'];
        $DB->delete('glpi_notificationtemplatetranslations', ['notificationtemplates_id' => $id]);
        $DB->delete('glpi_notifications_notificationtemplates', ['notificationtemplates_id' => $id]);
        $DB->delete(NotificationTemplate::getTable(), ['id' => $id]);
    }
}

/** Cria as 3 categorias de evento (`PlanningEventCategory`) que distinguem Evento Interno, Viagem e Reunião de um Evento Externo genérico — ver `EventTypes`. Rodado a cada instalação/atualização (`plugin_pellissariplus_install` roda nos dois casos), por isso é preciso não duplicar numa reinstalação: cada categoria só é criada se a configuração ainda não guarda um ID válido para ela. */
function plugin_pellissariplus_seed_event_categories(): void
{
    $variants = [EventTypes::EVENT_INTERNAL, EventTypes::EVENT_TRAVEL, EventTypes::EVENT_MEETING, EventTypes::EVENT_VISIT];

    foreach ($variants as $variant) {
        $existing_id = Settings::getCategoryId($variant);

        if ($existing_id > 0) {
            $category = new PlanningEventCategory();
            if ($category->getFromDB($existing_id)) {
                continue;
            }
        }

        $category = new PlanningEventCategory();
        $new_id   = $category->add([
            'name'    => EventTypes::seedCategoryName($variant),
            'comment' => __('Created by the Pellissari Plus plugin to tell this event type apart.', 'pellissariplus'),
        ]);

        if ($new_id) {
            Settings::setCategoryId($variant, (int) $new_id);
        }
    }
}

/**
 * Direitos do plugin, lidos pelo GLPI ao montar a matriz de perfis.
 *
 * @return array<string, string>
 */
function plugin_pellissariplus_getrights(): array
{
    return [
        Right::NAME => __('Planning (Pellissari Plus)', 'pellissariplus'),
    ];
}

/** Histórico de reservas (ver `ReservationHistory`) — os três hooks abaixo cobrem criar, editar e cancelar/apagar, INCLUSIVE pelo formulário nativo de reserva, que o plugin não controla diretamente. */
function plugin_pellissariplus_reservation_pre_add(Reservation $item): void
{
    $for_id = ReservationBehalf::getPendingForUserId();
    if ($for_id > 0) {
        $item->input['users_id'] = $for_id;
    }
}

function plugin_pellissariplus_reservation_add(Reservation $reservation): void
{
    ReservationHistory::log($reservation, ReservationHistory::ACTION_ADD);
    if (ReservationBehalf::hasPending()) {
        ReservationBehalf::record(
            (int) ($reservation->fields['id'] ?? 0),
            ReservationBehalf::getPendingForUserId()
        );
    }
}

function plugin_pellissariplus_reservation_update(Reservation $reservation): void
{
    ReservationHistory::log($reservation, ReservationHistory::ACTION_UPDATE);
}

function plugin_pellissariplus_reservation_purge(Reservation $reservation): void
{
    ReservationHistory::log($reservation, ReservationHistory::ACTION_PURGE);
}

/** ITEM_ADD / ITEM_UPDATE de uma validação ITIL (Ticket/Change/Problem): propaga a decisão da etapa para as validações que ficariam presas em "aguardando". */
function plugin_pellissariplus_validation_answered(CommonDBTM $item): void
{
    \GlpiPlugin\Pellissariplus\Service\ApprovalService::mirrorStepDecision($item);
}

/** PRE_ITEM_UPDATE de KnowbaseItem: se a base tem aprovadores e quem edita não é aprovador, represa a mudança de conteúdo como proposta pendente. */
function plugin_pellissariplus_kb_pre_update(KnowbaseItem $item): void
{
    if (!KbApproval::isEnabled()) {
        return;
    }

    $kb_id = (int) ($item->fields['id'] ?? 0);
    if ($kb_id <= 0 || !KbApproval::hasApprovers($kb_id)) {
        return;
    }

    $me = (int) Session::getLoginUserID();
    if ($me <= 0 || KbApproval::isApprover($kb_id, $me)) {
        return;
    }

    $old_name   = (string) ($item->fields['name'] ?? '');
    $old_answer = (string) ($item->fields['answer'] ?? '');
    $new_name   = isset($item->input['name']) ? (string) $item->input['name'] : $old_name;
    $new_answer = isset($item->input['answer']) ? (string) $item->input['answer'] : $old_answer;

    $changed = (isset($item->input['name']) && trim($new_name) !== trim($old_name))
        || (isset($item->input['answer']) && trim($new_answer) !== trim($old_answer));

    if (!$changed) {
        return;
    }

    unset($item->input['name'], $item->input['answer']);

    if (KbApproval::hasPendingProposal($kb_id)) {
        Session::addMessageAfterRedirect(
            htmlescape(__('This knowledge base already has a change waiting for approval. Your edit was not saved.', 'pellissariplus')),
            false,
            WARNING
        );
        return;
    }

    KbApprovalService::propose($kb_id, $me, $old_name, $old_answer, $new_name, $new_answer);

    Session::addMessageAfterRedirect(
        htmlescape(__('Your change was submitted for approval and will be published once approved.', 'pellissariplus')),
        false,
        INFO
    );
}

/** Rótulo legível do alvo (público-alvo) de uma base, para exibir na proposta. */
function plugin_pellissariplus_kb_target_label(string $itemtype, int $items_id): string
{
    $target_class = match ($itemtype) {
        KnowbaseItem_User::class    => User::class,
        Group_KnowbaseItem::class   => Group::class,
        KnowbaseItem_Profile::class => Profile::class,
        Entity_KnowbaseItem::class  => Entity::class,
        default                     => null,
    };
    if ($target_class === null) {
        return '#' . $items_id;
    }

    $obj = new $target_class();
    if (!$obj->getFromDB($items_id)) {
        return $target_class::getTypeName(1) . ' #' . $items_id;
    }

    $name = method_exists($obj, 'getFriendlyName')
        ? (string) $obj->getFriendlyName()
        : (string) ($obj->fields['completename'] ?? $obj->fields['name'] ?? ('#' . $items_id));

    return $target_class::getTypeName(1) . ': ' . $name;
}

/**
 * Guarda comum dos alvos (público-alvo) de uma base: quando um não-aprovador tenta
 * adicionar/remover um alvo de uma base com aprovadores, a ação é retida como proposta.
 */
function plugin_pellissariplus_kb_target_guard(CommonDBTM $item, string $action): void
{
    if (!KbApproval::isEnabled() || KbApproval::$suspendTargetGuard) {
        return;
    }

    $itemtype = get_class($item);
    $fk = KbApproval::targetTypes()[$itemtype] ?? null;
    if ($fk === null) {
        return;
    }

    $src   = $action === KbApproval::TARGET_ADD ? ($item->input ?? []) : ($item->fields ?? []);
    $kb_id = (int) ($src['knowbaseitems_id'] ?? 0);
    if ($kb_id <= 0 || !KbApproval::hasApprovers($kb_id)) {
        return;
    }

    // Para entidade, o alvo pode ser a entidade raiz (id 0) ou "sem restrição"
    // (entities_id nulo/'NULL' + no_entity_restriction); captura is_recursive.
    $is_entity = $itemtype === \Entity_KnowbaseItem::class;
    $extra     = [];
    if ($is_entity) {
        $raw_ent     = $src['entities_id'] ?? null;
        $no_restrict = !empty($src['no_entity_restriction'])
            || $raw_ent === null || $raw_ent === '' || $raw_ent === 'NULL';
        $items_id    = $no_restrict ? 0 : (int) $raw_ent;
        $extra       = [
            'is_recursive'          => (int) ($src['is_recursive'] ?? 0),
            'no_entity_restriction' => $no_restrict ? 1 : 0,
        ];
        $valid = true; // entidade sempre tem alvo (raiz, filha ou sem restrição)
    } else {
        $items_id = (int) ($src[$fk] ?? 0);
        if (\in_array($itemtype, [\Group_KnowbaseItem::class, \KnowbaseItem_Profile::class], true)) {
            $extra = ['is_recursive' => (int) ($src['is_recursive'] ?? 0)];
        }
        $valid = $items_id > 0;
    }
    if (!$valid) {
        return;
    }

    $me = (int) Session::getLoginUserID();
    if ($me <= 0 || KbApproval::isApprover($kb_id, $me)) {
        return;
    }

    // Retém a ação (cancela o add/purge nativo).
    $item->input = false;

    if (KbApproval::hasPendingTarget($kb_id, $itemtype, $items_id, $action)) {
        Session::addMessageAfterRedirect(
            htmlescape(__('This target change is already waiting for approval.', 'pellissariplus')),
            false,
            WARNING
        );
        return;
    }

    $label = ($is_entity && !empty($extra['no_entity_restriction']))
        ? \Entity::getTypeName(1) . ': ' . __('No restriction', 'pellissariplus')
        : plugin_pellissariplus_kb_target_label($itemtype, $items_id);
    if ($is_entity && (int) ($extra['is_recursive'] ?? 0) === 1 && empty($extra['no_entity_restriction'])) {
        $label .= ' (' . __('and child entities', 'pellissariplus') . ')';
    }

    KbApprovalService::proposeTarget(
        $kb_id,
        $me,
        $itemtype,
        $items_id,
        $action,
        $label,
        $extra
    );

    Session::addMessageAfterRedirect(
        htmlescape(__('Your target change was submitted for approval and will be applied once approved.', 'pellissariplus')),
        false,
        INFO
    );
}

/** PRE_ITEM_ADD das classes de visibilidade da base. */
function plugin_pellissariplus_kb_target_pre_add(CommonDBTM $item): void
{
    plugin_pellissariplus_kb_target_guard($item, KbApproval::TARGET_ADD);
}

/** PRE_ITEM_PURGE das classes de visibilidade da base. */
function plugin_pellissariplus_kb_target_pre_purge(CommonDBTM $item): void
{
    plugin_pellissariplus_kb_target_guard($item, KbApproval::TARGET_REMOVE);
}

/**
 * DISPLAY_CENTRAL — indicador na visão pessoal da home: lista as bases de conhecimento
 * com uma alteração aguardando a aprovação do usuário logado.
 */
function plugin_pellissariplus_kb_central(): void
{
    if (!KbApproval::isEnabled()) {
        return;
    }

    // O core emite este hook no Dashboard, na Visão pessoal, em outras abas do
    // central e na home do helpdesk: o bloco só aparece na Visão pessoal.
    $me = (int) Session::getLoginUserID();
    if ($me <= 0 || !plugin_pellissariplus_in_personal_view()) {
        return;
    }

    $pending = KbApproval::getPendingForApprover($me);
    if ($pending === []) {
        return;
    }

    global $CFG_GLPI;
    $root      = (string) ($CFG_GLPI['root_doc'] ?? '');
    $total     = count($pending);
    $displayed = min(max(0, (int) ($_SESSION['glpidisplay_count_on_home'] ?? $total)), $total);
    $color     = '#f59f00';

    // Mesmos parâmetros de Ticket::showCentralList (cards da visão pessoal):
    // título com contador "X em Y" (Html::makeTitle) e colunas com cabeçalho.
    $twig_params = [
        'class'       => 'table table-borderless table-striped table-hover card-table',
        'header_rows' => [[[
            'colspan' => 4,
            'content' => Html::makeTitle(__('Knowledge bases waiting for your approval', 'pellissariplus'), $displayed, $total),
        ]]],
        'rows'        => [],
    ];

    if ($displayed > 0) {
        $twig_params['header_rows'][] = [
            ['content' => __('ID'), 'style' => 'width: 75px'],
            ['content' => __('Proposed by', 'pellissariplus'), 'style' => 'width: 20%'],
            ['content' => __('Pending changes', 'pellissariplus'), 'style' => 'width: 20%'],
            __('Knowledge base', 'pellissariplus'),
        ];

        foreach (array_slice($pending, 0, $displayed) as $p) {
            $kb_id = (int) $p['knowbaseitems_id'];
            $url   = $root . '/front/knowbaseitem.form.php?id=' . $kb_id
                . '&forcetab=' . urlencode('GlpiPlugin\\Pellissariplus\\KbApproval$1');

            $authors = [];
            foreach ($p['users_ids'] as $uid) {
                $authors[] = '<i class="fs-4 ti ti-user text-muted me-1"></i>' . htmlescape(getUserName((int) $uid));
            }

            $n    = (int) $p['count'];
            $date = (string) $p['last_date'];
            $info = sprintf(_n('%d change', '%d changes', $n, 'pellissariplus'), $n);
            if ($date !== '') {
                $info = sprintf(__('%1$s (%2$s)'), $info, Html::convDateTime($date));
            }

            $twig_params['rows'][] = ['values' => [
                ['content' => "<div class='badge_block' style='border-color: $color'><span style='background: $color'></span>&nbsp;"
                    . htmlescape(sprintf(__('%1$s: %2$s'), __('ID'), $kb_id)) . '</div>'],
                implode('<br>', $authors),
                htmlescape($info),
                '<a href="' . htmlescape($url) . '"><span class="b">' . htmlescape((string) $p['kb_name']) . '</span></a>',
            ]];
        }
    }

    $table = \Glpi\Application\View\TemplateRenderer::getInstance()->render('components/table.html.twig', $twig_params);

    // O hook é emitido numa <table> acima da grade; o card é movido para dentro da
    // grade (masonry) como primeiro item, igual aos cards nativos.
    echo '<tr class="pl-kb-central-row"><td class="p-0">';
    echo '<div class="card pl-kb-central-card"><div class="card-body p-0">' . $table . '</div></div>';
    echo '</td></tr>';
    echo <<<'JS'
<script>
$(function () {
    $('.pl-kb-central-card').each(function () {
        const card = $(this);
        const row  = card.closest('tr');
        const grid = row.closest('table').nextAll('[id^="home-dashboard"]').first().find('.masonry_grid').first();
        if (!grid.length) {
            return;
        }
        const item = $('<div class="grid-item col-xl-6"></div>').append(card);
        grid.prepend(item);
        row.remove();
        const msnry = window['msnry_' + grid.prop('id')];
        if (msnry) {
            msnry.reloadItems();
            msnry.layout();
        }
    });
});
</script>
JS;
}

/** True quando o hook DISPLAY_CENTRAL está sendo emitido pela aba "Visão pessoal" (Central::showMyView). */
function plugin_pellissariplus_in_personal_view(): bool
{
    foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (($frame['function'] ?? '') === 'showMyView' && is_a($frame['class'] ?? '', \Central::class, true)) {
            return true;
        }
    }
    return false;
}

/**
 * POST_ITEM_FORM.
 *
 * @param array{item?: object} $params
 */
function plugin_pellissariplus_post_item_form(array $params): void
{
    $item = $params['item'] ?? null;
    if ($item instanceof \TaskCategory) {
        TaskCategoryConfig::showFormField((int) $item->getID());
        return;
    }

    if ($item instanceof \Group && SlaService::isEnabled()) {
        GroupSla::showFormField($item);
    }
}

/** ITEM_ADD / PRE_ITEM_UPDATE de Group — persiste o SLA do grupo lido dos campos injetados por `plugin_pellissariplus_post_item_form()`. PRE_ITEM_UPDATE (e não ITEM_UPDATE) porque o core não dispara item_update quando nenhuma coluna do próprio grupo mudou. */
function plugin_pellissariplus_group_sla_save(\Group $item): void
{
    if (
        !is_array($item->input)
        || (!isset($item->input['_pellissariplus_slas_id_tto']) && !isset($item->input['_pellissariplus_slas_id_ttr']))
    ) {
        return;
    }

    $id = (int) ($item->fields['id'] ?? $item->input['id'] ?? 0);
    if ($id <= 0) {
        return;
    }

    GroupSla::saveForGroup($id, [
        'slas_id_tto' => (int) ($item->input['_pellissariplus_slas_id_tto'] ?? 0),
        'slas_id_ttr' => (int) ($item->input['_pellissariplus_slas_id_ttr'] ?? 0),
    ]);
}

/** ITEM_PURGE de Group — remove a configuração de SLA do grupo. */
function plugin_pellissariplus_group_purge(\Group $item): void
{
    GroupSla::deleteForGroup((int) $item->getID());
}

/**
 * PRE_ITIL_INFO_SECTION — painel "Prazos de SLA" no topo do painel lateral do chamado.
 *
 * @param array{item?: object} $params
 */
function plugin_pellissariplus_pre_itil_info_section(array $params): void
{
    $item = $params['item'] ?? null;
    if ($item instanceof \Ticket) {
        SlaPanelController::render($item);
    }
}

/** ITEM_ADD / ITEM_UPDATE de TaskCategory — persiste a regra de anexo obrigatório lida do campo injetado por `plugin_pellissariplus_post_item_form()`. Só grava quando o campo veio no input (o formulário do plugin o inclui); uma criação por API que não o envie mantém o default (não exigir). */
function plugin_pellissariplus_taskcategory_save(TaskCategory $item): void
{
    if (!isset($item->input['require_attachment_on_complete'])) {
        return;
    }

    $id = (int) ($item->fields['id'] ?? 0);
    if ($id <= 0) {
        return;
    }

    TaskCategoryConfig::saveForCategory($id, [
        'require_attachment_on_complete' => (int) $item->input['require_attachment_on_complete'] === 1 ? 1 : 0,
    ]);
}

/**
 * Adiciona à lista/busca de Categoria de tarefa uma coluna que mostra se a
 * categoria exige anexo para concluir — assim a regra fica visível na listagem,
 * não só ao abrir o formulário. Join `child` sobre a nossa tabela de config
 * (sem linha = "Não").
 *
 * @param string $itemtype
 * @return array<int, array<string, mixed>>
 */
function plugin_pellissariplus_getAddSearchOptionsNew($itemtype)
{
    if ($itemtype === \Group::class) {
        $sla_option = static function (int $id, string $field, string $name): array {
            return [
                'id'            => $id,
                'table'         => \SLA::getTable(),
                'field'         => 'name',
                'linkfield'     => $field,
                'name'          => $name,
                'datatype'      => 'dropdown',
                'massiveaction' => false,
                'joinparams'    => [
                    'beforejoin' => [
                        'table'      => GroupSla::TABLE,
                        'joinparams' => ['jointype' => 'child'],
                    ],
                ],
            ];
        };

        return [
            $sla_option(9710, 'slas_id_tto', __('Group SLA - time to own', 'pellissariplus')),
            $sla_option(9711, 'slas_id_ttr', __('Group SLA - time to resolve', 'pellissariplus')),
        ];
    }

    if ($itemtype !== \TaskCategory::class) {
        return [];
    }

    return [
        [
            'id'            => 9700,
            'table'         => TaskCategoryConfig::TABLE,
            'field'         => 'require_attachment_on_complete',
            'name'          => __('Require attachment to conclude', 'pellissariplus'),
            'datatype'      => 'bool',
            'massiveaction' => false,
            'joinparams'    => [
                'jointype' => 'child',
            ],
        ],
    ];
}

/**
 * USE_RULES — reinjeta os valores dos nossos critérios (status/modelo/categoria da tarefa) a CADA iteração do motor de regras.
 *
 * @param array{rule_itemtype: string, values: array{input: array, params: array}} $params
 * @return array<string, int>
 */
function plugin_pellissariplus_ruleCollectionPrepareInputDataForProcess(array $params): array
{
    $task = $params['values']['params']['task'] ?? null;
    if (!($task instanceof \CommonITILTask)) {
        return [];
    }

    return [
        'pellissariplus_task_status'   => (int) ($task->fields['state'] ?? 0),
        'pellissariplus_task_template' => (int) ($task->fields['tasktemplates_id'] ?? 0),
        'pellissariplus_task_category' => (int) ($task->fields['taskcategories_id'] ?? 0),
    ];
}

/**
 * USE_RULES — critérios disponíveis nos módulos de regras de negócios (RuleTicket, RuleChange, RuleProblem) para condições de tarefa concluída.
 *
 * @param array{rule_itemtype: string} $params
 * @return array<string, array<string, mixed>>
 */
function plugin_pellissariplus_getRuleCriteria(array $params): array
{

    return [
        'pellissariplus_task_status' => [
            'name'  => __('Task status', 'pellissariplus'),
            'type'  => 'dropdown',
            'table' => TaskState::TABLE,
        ],
        'pellissariplus_task_template' => [
            'name'  => __('Task template', 'pellissariplus'),
            'type'  => 'dropdown',
            'table' => 'glpi_tasktemplates',
        ],
        'pellissariplus_task_category' => [
            'name'  => __('Task category', 'pellissariplus'),
            'type'  => 'dropdown',
            'table' => 'glpi_taskcategories',
        ],
    ];
}

/**
 * USE_RULES — não adicionamos ações próprias.
 *
 * @param array{rule_itemtype: string} $params
 * @return array<string, array<string, mixed>>
 */
function plugin_pellissariplus_getRuleActions(array $params): array
{
    return [];
}

/**
 * AUTO_GET_DROPDOWN — registra os dropdowns do plugin em Configuração > Listas Suspensas.
 *
 * @return array<class-string, string>
 */
function plugin_pellissariplus_getDropdown(): array
{
    return [
        TaskCompletionTemplate::class => TaskCompletionTemplate::getTypeName(2),
    ];
}

/**
 * USE_RULES — não temos ações próprias (usamos a ação nativa "Modelo de tarefa").
 *
 * @param array{output: array, action: \RuleAction, params: array} $params
 * @return array
 */
function plugin_pellissariplus_executeActions(array $params): array
{
    return $params['output'] ?? [];
}
