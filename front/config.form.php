<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * Configuração do plugin.
 *
 * Fica atrás do direito READ_ALL: são chaves globais que mudam o alcance da
 * visibilidade de todo mundo (por exemplo, tornar a equipe recursiva), então
 * quem as edita já precisa ser alguém com visão administrativa da agenda.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Refactorytools\EventProvider;
use GlpiPlugin\Refactorytools\EventTypes;
use GlpiPlugin\Refactorytools\Menu;
use GlpiPlugin\Refactorytools\ReservationView;
use GlpiPlugin\Refactorytools\Right;
use GlpiPlugin\Refactorytools\Settings;
use GlpiPlugin\Refactorytools\Share;
use GlpiPlugin\Refactorytools\TaskCategoryConfig;

Session::checkRight(Right::NAME, Right::READ_ALL);

// CSRF já é validado (e o token consumido) pelo CheckCsrfListener do kernel
// antes deste arquivo ser incluído — repetir a checagem aqui derrubaria todo
// POST com 403. Ver a nota longa em ajax/share.php.
if (isset($_POST['update'])) {
    Settings::save($_POST);

    // As cores chegam como `type_color[<itemtype>]` e são gravadas à parte:
    // `Settings::save()` só aceita chaves escalares conhecidas, e misturar um
    // array nele abriria a porta para gravar estrutura arbitrária no contexto
    // do plugin.
    if (isset($_POST['type_color']) && is_array($_POST['type_color'])) {
        Settings::saveTypeColors($_POST['type_color']);
    }
    if (isset($_POST['reservation_type_color']) && is_array($_POST['reservation_type_color'])) {
        Settings::saveReservationTypeColors($_POST['reservation_type_color']);
    }
    if (isset($_POST['reservation_item_color']) && is_array($_POST['reservation_item_color'])) {
        Settings::saveReservationItemColors($_POST['reservation_item_color']);
    }

    // Nome de campo DIFERENTE da chave de configuração (`reservation_report_users`,
    // uma string CSV) de propósito: `Settings::save()` já rodou acima e só
    // aceita chaves escalares conhecidas — se o multiselect abaixo se
    // chamasse igual, o array cru do POST teria ido parar lá, gravado como
    // valor inválido no contexto do plugin.
    //
    // `_defined` é a mesma convenção de `_<campo>_defined` que o resto do
    // plugin já usa — sem ela, desmarcar todo mundo do multiselect chegaria
    // aqui como "campo ausente" (jQuery não serializa array vazio), e a
    // lista antiga nunca seria realmente esvaziada.
    if (($_POST['reservation_report_user_ids_defined'] ?? '') === '1') {
        $users = $_POST['reservation_report_user_ids'] ?? [];
        Settings::saveReservationReportUserIds(is_array($users) ? $users : [$users]);
    }

    if (($_POST['reservation_report_group_ids_defined'] ?? '') === '1') {
        $groups = $_POST['reservation_report_group_ids'] ?? [];
        Settings::saveReservationReportGroupIds(is_array($groups) ? $groups : [$groups]);
    }

    // Mesma convenção de `_defined` acima: sem ela, desmarcar TODOS os tipos
    // chegaria como "campo ausente" e nenhum ficaria realmente desligado.
    if (($_POST['enabled_types_defined'] ?? '') === '1') {
        $enabled = $_POST['enabled_types'] ?? [];
        $enabled = is_array($enabled) ? $enabled : [$enabled];
        $disabled = array_diff(EventTypes::getAll(), $enabled);
        Settings::saveDisabledTypes($disabled);
    }

    Session::addMessageAfterRedirect(
        htmlescape(__('Configuration saved.', 'refactorytools')),
        false,
        INFO
    );
    Html::back();
    return;
}

$section = match($_GET['section'] ?? '') {
    'reservations' => 'reservations',
    'tasks'        => 'tasks',
    default        => '',
};

// Salva regra de categoria de tarefa (seção tasks)
if ($section === 'tasks' && isset($_POST['_rt_task_category_save'])) {
    $category_id = (int) ($_POST['taskcategories_id'] ?? 0);
    if ($category_id > 0) {
        TaskCategoryConfig::saveForCategory($category_id, [
            'require_attachment_on_complete' => isset($_POST['require_attachment_on_complete']) ? 1 : 0,
        ]);
        Session::addMessageAfterRedirect(
            htmlescape(__('Configuration saved.', 'refactorytools')),
            false,
            INFO
        );
    }
    Html::back();
    return;
}

Html::header(
    __('Plugin configuration', 'refactorytools'),
    $_SERVER['PHP_SELF'],
    'config',
    'plugins',
    'refactorytools'
);

// Carrega categorias de tarefa apenas quando necessário
$task_categories = [];
$task_configs    = [];
if ($section === 'tasks') {
    global $DB;
    foreach ($DB->request(['FROM' => 'glpi_taskcategories', 'ORDER' => 'name']) as $row) {
        $task_categories[(int) $row['id']] = $row['name'];
    }
    $task_configs = TaskCategoryConfig::getAllConfigs();
}

TemplateRenderer::getInstance()->display('@refactorytools/config.html.twig', [
    'section'       => $section,
    'settings'      => Settings::getAll(),
    'level_labels'  => Share::getLevelLabels(),
    'mode_labels'   => Settings::getModeLabels(),
    'types'         => EventProvider::getAvailableTypesForAdmin(),
    'reservation_types' => ReservationView::getReservableTypesForAdmin(),
    'reservation_items' => ReservationView::getReservableItemsForAdmin(),
    'reservation_report_user_ids'  => Settings::getReservationReportUserIds(),
    'reservation_report_group_ids' => Settings::getReservationReportGroupIds(),
    'task_categories' => $task_categories,
    'task_configs'    => $task_configs,
    'csrf'          => Session::getNewCSRFToken(),
]);

Html::footer();
