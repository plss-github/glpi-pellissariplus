<?php

/**
 * Único ponto de diferença entre GLPI 11 e GLPI 12 no código do plugin.
 *
 * O GLPI 12 tipou as propriedades de CommonDBTM (`public static string $rightname`,
 * `public bool $dohistory`); o 11 não. O PHP exige que a classe filha redeclare a
 * propriedade com o MESMO tipo da mãe, então nenhuma declaração única serve às duas
 * versões. As classes afetadas guardam o corpo num trait (`*Trait`) e são declaradas
 * em `if (Compat::typedItemProperties()) { ... } else { ... }`, mudando só essas linhas.
 *
 * Detecta pela própria propriedade (reflexão), não pelo número de versão.
 */

namespace GlpiPlugin\Pellissariplus\Support;

final class Compat
{
    private static ?bool $typed = null;

    public static function typedItemProperties(): bool
    {
        if (self::$typed === null) {
            self::$typed = (new \ReflectionProperty(\CommonDBTM::class, 'rightname'))->hasType();
        }
        return self::$typed;
    }

    /**
     * GLPI 12: vários OLAs por chamado (`Item_Ola`, cada OLA ligado a um grupo).
     * GLPI 11: um OLA de atendimento e um de solução, gravados no próprio chamado.
     */
    public static function multipleOlas(): bool
    {
        return class_exists(\Item_Ola::class);
    }
}
