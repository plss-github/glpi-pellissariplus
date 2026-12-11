<?php

/** Refactory */

namespace GlpiPlugin\Pellissariplus;

use Session;

final class NativeRedirect
{
    /** Parâmetros que indicam um uso da tela nativa que o plugin não substitui. */
    private const PASSTHROUGH_PARAMS = [
        'genical',
        'checkavailability',
        '_in_modal',
        'ajax',
    ];

    public static function handle(): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        if (PHP_SAPI === 'cli') {
            return;
        }

        foreach (self::PASSTHROUGH_PARAMS as $param) {
            if (isset($_GET[$param]) || isset($_POST[$param])) {
                return;
            }
        }

        if (!Session::getLoginUserID()) {
            return;
        }

        $target = self::getTarget();

        if ($target === null) {
            return;
        }

        $target = $CFG_GLPI['root_doc'] . $target;

        if (headers_sent()) {
            return;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        header('Location: ' . $target, true, 302);
        exit;
    }

    /** Para onde esta requisição deve ser desviada, ou null para deixá-la seguir para o core. */
    private static function getTarget(): ?string
    {
        $path = self::getRequestPath();

        if ($path === null) {
            return null;
        }

        if (
            str_ends_with($path, '/front/planning.php')
            && Settings::isTrue('override_native_planning')
            && Right::canUse()
        ) {
            return Menu::getRefactoryPage();
        }

        if (
            str_ends_with($path, '/front/reservation.php')
            && Settings::isTrue('override_native_reservation')
            && ReservationView::canView()
        ) {

            if ((int) ($_GET['reservationitems_id'] ?? 0) > 0) {
                return null;
            }

            return ReservationMenu::getPage();
        }

        return null;
    }

    /** O GLPI 11 serve os arquivos legados através de `public/index.php`, então `SCRIPT_NAME` aponta para o front controller. Quem carrega o caminho original é a URI da requisição. */
    private static function getRequestPath(): ?string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if ($uri === '') {
            return null;
        }

        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }

        return rtrim($path, '/');
    }
}
