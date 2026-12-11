<?php

/** Entrada de menu do plugin em Assistência. */

namespace GlpiPlugin\Pellissariplus;

use CommonGLPI;
use Planning;

class Menu extends CommonGLPI
{
    /** Chave do item nativo dentro de `$menu['helpdesk']['content']`. O core monta essa chave como `strtolower(Planning::class)`. */
    private const NATIVE_KEY = 'planning';

    public static function getTypeName($nb = 0)
    {
        return __('Pellissari Plus', 'pellissariplus');
    }

    public static function getMenuName()
    {
        return self::getTypeName();
    }

    public static function getIcon()
    {
        return 'ti ti-calendar-week';
    }

    public static function canView(): bool
    {
        return Right::canUse();
    }

    /** Chave usada como `$item` em `Html::header()`. */
    public static function getMenuItemKey(): string
    {
        return Settings::isTrue('override_native_planning')
            ? self::NATIVE_KEY
            : strtolower(self::class);
    }

    /**
     * @return array<string, mixed>
     */
    public static function getMenuContent()
    {
        $menu = [
            'title' => self::getMenuName(),
            'page'  => self::getRefactoryPage(),
            'icon'  => self::getIcon(),
        ];

        $menu['options'] = self::getOptions();

        return $menu;
    }

    /**
     * Substitui o item "Planejamento" do setor Assistência pelo do plugin.
     *
     * @param array<string, mixed> $menu
     * @return array<string, mixed>
     */
    public static function redefineMenus(array $menu): array
    {
        $own_key = strtolower(self::class);

        if (!Settings::isTrue('override_native_planning')) {
            return $menu;
        }

        if (!Right::canUse()) {
            return $menu;
        }

        if (!isset($menu['helpdesk']['content'][self::NATIVE_KEY])) {

            return $menu;
        }

        $native = $menu['helpdesk']['content'][self::NATIVE_KEY];

        $menu['helpdesk']['content'][self::NATIVE_KEY] = array_merge($native, [
            'page'    => self::getRefactoryPage(),

            'options' => array_merge($native['options'] ?? [], self::getOptions()),
        ]);

        unset($menu['helpdesk']['content'][$own_key]);

        return $menu;
    }

    /**
     * Submenu do plugin, compartilhado pelos dois modos.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function getOptions(): array
    {
        $options = [];

        $options['refactory_agenda'] = [
            'title' => __('Schedule', 'pellissariplus'),
            'page'  => self::getRefactoryPage(),
            'icon'  => self::getIcon(),
            'links' => [
                'search' => self::getRefactoryPage(),
            ],
        ];

        $options['refactory_share'] = [
            'title' => Share::getTypeName(2),
            'page'  => '/plugins/pellissariplus/front/share.php',
            'icon'  => Share::getIcon(),
            'links' => [
                'search' => '/plugins/pellissariplus/front/share.php',
            ],
        ];

        if (Right::has(Right::READ_ALL)) {
            $options['refactory_config'] = [
                'title' => __('Configuration', 'pellissariplus'),
                'page'  => '/plugins/pellissariplus/front/config.form.php',
                'icon'  => 'ti ti-settings',
                'links' => [
                    'search' => '/plugins/pellissariplus/front/config.form.php',
                ],
            ];
            $options['refactory_completion_tpl'] = [
                'title' => \GlpiPlugin\Pellissariplus\TaskCompletionTemplate::getTypeName(2),
                'page'  => '/plugins/pellissariplus/front/taskcompletiontemplate.php',
                'icon'  => \GlpiPlugin\Pellissariplus\TaskCompletionTemplate::getIcon(),
                'links' => [
                    'search' => '/plugins/pellissariplus/front/taskcompletiontemplate.php',
                    'add'    => '/plugins/pellissariplus/front/taskcompletiontemplate.form.php',
                ],
            ];
        }

        return $options;
    }

    public static function getRefactoryPage(): string
    {
        return '/plugins/pellissariplus/front/pellissariplus.php';
    }

    /** Rótulo da tela. Com a substituição ligada usa o nome do core ("Planejamento"), para a tela combinar com o item de menu que a abriu. */
    public static function getScreenTitle(): string
    {
        return Settings::isTrue('override_native_planning')
            ? Planning::getTypeName(1)
            : self::getTypeName();
    }
}
