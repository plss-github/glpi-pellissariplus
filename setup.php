<?php

/**
 * Pellissari Plus — plugin GLPI 11.0.x.
 *
 * Licença: AGPL-3.0. O GLPI é GPL-3.0-or-later; a GPLv3 §13 permite combinar
 * código GPLv3 com AGPLv3 num mesmo programa — ver LICENSE.
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Pellissariplus\EntityConfig;
use GlpiPlugin\Pellissariplus\EventNoteItem;
use GlpiPlugin\Pellissariplus\KbApproval;
use GlpiPlugin\Pellissariplus\KbProposalItem;
use GlpiPlugin\Pellissariplus\Menu;
use GlpiPlugin\Pellissariplus\NativeRedirect;
use GlpiPlugin\Pellissariplus\NotificationTargetEventNoteItem;
use GlpiPlugin\Pellissariplus\PluginConfig;
use GlpiPlugin\Pellissariplus\ProfileRights;
use GlpiPlugin\Pellissariplus\ReservationMenu;
use GlpiPlugin\Pellissariplus\Share;
use GlpiPlugin\Pellissariplus\SlaTimeline;
use GlpiPlugin\Pellissariplus\TaskCompletionTemplate;
use GlpiPlugin\Pellissariplus\TaskManager;
use GlpiPlugin\Pellissariplus\Service\SlaService;

define('PLUGIN_PELLISSARIPLUS_VERSION', '2.2.0');

define('PLUGIN_PELLISSARIPLUS_MIN_GLPI', '11.0.0');
define('PLUGIN_PELLISSARIPLUS_MAX_GLPI', '12.1.0');

/** Init: registrado a cada carregamento do GLPI. */
function plugin_init_pellissariplus(): void
{
    /** @var array $CFG_GLPI */
    global $PLUGIN_HOOKS, $CFG_GLPI;

    // GLPI 11 usa a flag CSRF_COMPLIANT; o GLPI 12 removeu a constante (o CSRF
    // passou a ser sempre imposto pelo core). Referenciar a constante inexistente
    // dá fatal, então só define quando ela existe. defined() com string não dispara
    // o erro de "constante indefinida".
    if (defined('Glpi\\Plugin\\Hooks::CSRF_COMPLIANT')) {
        $PLUGIN_HOOKS[constant('Glpi\\Plugin\\Hooks::CSRF_COMPLIANT')]['pellissariplus'] = true;
    }

    $PLUGIN_HOOKS['menu_toadd']['pellissariplus'] = [
        'helpdesk' => Menu::class,
    ];

    Plugin::registerClass(ProfileRights::class, ['addtabon' => Profile::class]);
    Plugin::registerClass(PluginConfig::class, ['addtabon' => Config::class]);
    Plugin::registerClass(Share::class);
    Plugin::registerClass(TaskCompletionTemplate::class, ['addtabon' => Config::class]);

    $PLUGIN_HOOKS[Hooks::USE_RULES]['pellissariplus'] = ['RuleTicket', 'RuleChange', 'RuleProblem'];
    Plugin::registerClass(EntityConfig::class, ['addtabon' => Entity::class]);

    Plugin::registerClass(EventNoteItem::class, ['notificationtemplates_types' => true]);

    Plugin::registerClass(KbProposalItem::class, ['notificationtemplates_types' => true]);
    if (KbApproval::isEnabled()) {
        Plugin::registerClass(KbApproval::class, ['addtabon' => KnowbaseItem::class]);
        $PLUGIN_HOOKS[Hooks::DISPLAY_CENTRAL]['pellissariplus'] = 'plugin_pellissariplus_kb_central';
    }

    if (SlaService::isEnabled()) {
        Plugin::registerClass(SlaTimeline::class, ['addtabon' => Ticket::class]);
    }

    $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['pellissariplus'] = 'plugin_pellissariplus_redefine_menus';

    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['pellissariplus'] = 'front/config.form.php';

    $PLUGIN_HOOKS[Hooks::POST_INIT]['pellissariplus'] = NativeRedirect::class . '::handle';

    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['pellissariplus'] = [
        Reservation::class       => 'plugin_pellissariplus_reservation_add',
        TaskCategory::class      => 'plugin_pellissariplus_taskcategory_save',
        TicketValidation::class  => 'plugin_pellissariplus_validation_answered',
        ChangeValidation::class  => 'plugin_pellissariplus_validation_answered',
        ProblemValidation::class => 'plugin_pellissariplus_validation_answered',
        Group::class             => 'plugin_pellissariplus_group_sla_save',
        Group_Ticket::class      => [SlaService::class, 'onGroupLinked'],
        Ticket::class            => [SlaService::class, 'onTicketAdded'],
        ITILFollowup::class      => [SlaService::class, 'onTicketActivity'],
        TicketTask::class        => [SlaService::class, 'onTicketActivity'],
        // GLPI 12 (no 11 a classe não existe e o hook nunca dispara)
        'Item_Ola'               => [SlaService::class, 'onOlaAdded'],
    ];
    $PLUGIN_HOOKS[Hooks::ITEM_UPDATE]['pellissariplus'] = [
        Reservation::class       => 'plugin_pellissariplus_reservation_update',
        TicketTask::class        => [TaskManager::class, 'itemUpdated'],
        ChangeTask::class        => [TaskManager::class, 'itemUpdated'],
        ProblemTask::class       => [TaskManager::class, 'itemUpdated'],
        TicketValidation::class  => 'plugin_pellissariplus_validation_answered',
        ChangeValidation::class  => 'plugin_pellissariplus_validation_answered',
        ProblemValidation::class => 'plugin_pellissariplus_validation_answered',
        Ticket::class            => [SlaService::class, 'onTicketUpdated'],
    ];

    $PLUGIN_HOOKS[Hooks::POST_ITEM_FORM]['pellissariplus'] = 'plugin_pellissariplus_post_item_form';
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['pellissariplus'] = [
        Reservation::class => 'plugin_pellissariplus_reservation_purge',
        Ticket::class      => [SlaService::class, 'onTicketPurged'],
        Group::class       => 'plugin_pellissariplus_group_purge',
        Group_Ticket::class => [SlaService::class, 'onGroupUnlinked'],
    ];

    $PLUGIN_HOOKS[Hooks::PRE_ITIL_INFO_SECTION]['pellissariplus'] = 'plugin_pellissariplus_pre_itil_info_section';

    $PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD]['pellissariplus'] = [
        Reservation::class           => 'plugin_pellissariplus_reservation_pre_add',
        KnowbaseItem_User::class     => 'plugin_pellissariplus_kb_target_pre_add',
        Group_KnowbaseItem::class    => 'plugin_pellissariplus_kb_target_pre_add',
        KnowbaseItem_Profile::class  => 'plugin_pellissariplus_kb_target_pre_add',
        Entity_KnowbaseItem::class   => 'plugin_pellissariplus_kb_target_pre_add',
        SlaLevel_Ticket::class       => [SlaService::class, 'onLevelPreAdd'],
    ];

    $PLUGIN_HOOKS[Hooks::PRE_ITEM_PURGE]['pellissariplus'] = [
        KnowbaseItem_User::class     => 'plugin_pellissariplus_kb_target_pre_purge',
        Group_KnowbaseItem::class    => 'plugin_pellissariplus_kb_target_pre_purge',
        KnowbaseItem_Profile::class  => 'plugin_pellissariplus_kb_target_pre_purge',
        Entity_KnowbaseItem::class   => 'plugin_pellissariplus_kb_target_pre_purge',
    ];

    $PLUGIN_HOOKS[Hooks::PRE_ITEM_UPDATE]['pellissariplus'] = [
        TicketTask::class   => [TaskManager::class, 'preItemUpdate'],
        ChangeTask::class   => [TaskManager::class, 'preItemUpdate'],
        ProblemTask::class  => [TaskManager::class, 'preItemUpdate'],

        TaskCategory::class  => 'plugin_pellissariplus_taskcategory_save',
        KnowbaseItem::class  => 'plugin_pellissariplus_kb_pre_update',
        Group::class         => 'plugin_pellissariplus_group_sla_save',
        Ticket::class        => [SlaService::class, 'onTicketPreUpdate'],
    ];

    $PLUGIN_HOOKS[Hooks::POST_SHOW_ITEM]['pellissariplus'] = 'plugin_pellissariplus_post_show_item';

    $CFG_GLPI['javascript']['helpdesk'][strtolower(Menu::class)] = ['fullcalendar'];
    $CFG_GLPI['javascript']['helpdesk']['planning'] = array_values(array_unique(array_merge(
        $CFG_GLPI['javascript']['helpdesk']['planning'] ?? [],
        ['fullcalendar']
    )));

    $CFG_GLPI['javascript']['tools'][ReservationMenu::getMenuItemKey()] = array_values(array_unique(array_merge(
        $CFG_GLPI['javascript']['tools'][ReservationMenu::getMenuItemKey()] ?? [],
        ['fullcalendar']
    )));

    // Os assets só interessam a quem está logado (não carrega na tela de login).
    if (Session::getLoginUserID()) {
        $PLUGIN_HOOKS[Hooks::ADD_CSS]['pellissariplus']        = plugin_pellissariplus_asset_stamp('css/pellissariplus.css');
        $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['pellissariplus'] = plugin_pellissariplus_asset_stamp('js/pellissariplus.js');
    }
}

/** Caminho de um asset do plugin (relativo a public/) com carimbo de conteúdo. */
function plugin_pellissariplus_asset_stamp(string $relative): string
{
    $file = __DIR__ . '/public/' . $relative;
    $meta = @filemtime($file) . '-' . @filesize($file);
    return 'public/' . $relative . '?h=' . substr(sha1($meta), 0, 10);
}

/**
 * @param array{item: object, options: array} $params
 */
function plugin_pellissariplus_post_show_item(array $params): void
{
    TaskManager::postShowItem($params);
}

function plugin_pellissariplus_redefine_menus(array $menu): array
{
    $menu = Menu::redefineMenus($menu);

    return ReservationMenu::redefineMenus($menu);
}

/** Metadados exibidos na tela de plugins. */
function plugin_version_pellissariplus(): array
{
    return [
        'name'         => 'Pellissari Plus',
        'version'      => PLUGIN_PELLISSARIPLUS_VERSION,
        'author'       => 'Pellissari',
        'license'      => 'AGPL-3.0',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_PELLISSARIPLUS_MIN_GLPI,
                'max' => PLUGIN_PELLISSARIPLUS_MAX_GLPI,
            ],
            'php' => [
                'min' => '8.2',
            ],
        ],
    ];
}

/** Pré-requisitos de ambiente (o GLPI já valida `requirements` acima). */
function plugin_pellissariplus_check_prerequisites(): bool
{
    return true;
}

/** Rede de segurança para atualizações do GLPI: confirma que as peças do core das quais este plugin depende diretamente ainda existem. Se uma delas for renomeada/removida numa versão futura, a ativação falha aqui com mensagem clara, em vez de o plugin quebrar num fatal error numa tela aleatória. */
function plugin_pellissariplus_check_config($verbose = false): bool
{
    /** @var array $CFG_GLPI */
    /** @var \DBmysql $DB */
    global $CFG_GLPI, $DB;

    $checks = [
        '\Planning::$rightname'              => property_exists(Planning::class, 'rightname'),
        '\Planning::READALL / READGROUP'     => defined(Planning::class . '::READALL')
                                                 && defined(Planning::class . '::READGROUP'),
        "CFG_GLPI['planning_types']"          => isset($CFG_GLPI['planning_types'])
                                                 && is_array($CFG_GLPI['planning_types']),

        '\PlanningExternalEvent::populatePlanning()' => class_exists('PlanningExternalEvent')
                                                 && method_exists('PlanningExternalEvent', 'populatePlanning'),
        '\PlanningEventCategory'             => class_exists('PlanningEventCategory'),
        '\Reminder::populatePlanning()'      => class_exists('Reminder')
                                                 && method_exists('Reminder', 'populatePlanning'),
        '\Html::requireJs()'                 => method_exists(Html::class, 'requireJs'),
        '\Profile::displayRightsChoiceMatrix()' => method_exists(Profile::class, 'displayRightsChoiceMatrix'),
        '\ProfileRight::addProfileRights()'  => method_exists(ProfileRight::class, 'addProfileRights'),

        'glpi_users.users_id_supervisor'      => $DB->fieldExists('glpi_users', 'users_id_supervisor'),
    ];

    $missing = array_keys(array_filter($checks, static fn($ok) => !$ok));

    if ($missing !== []) {
        if ($verbose) {
            echo __('Pellissari Plus: GLPI dependencies not found or incompatible:', 'pellissariplus')
                . ' ' . implode(', ', $missing);
        }
        return false;
    }

    return true;
}
