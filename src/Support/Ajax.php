<?php

/** Helpers compartilhados para endpoints AJAX (camada HTTP). */

namespace GlpiPlugin\Pellissariplus\Support;

final class Ajax
{
    /**
     * Entrada unificada: $_POST e, se o corpo for JSON, também o JSON decodificado.
     *
     * @return array<string, mixed>
     */
    public static function input(): array
    {
        $data = $_POST;
        if (str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
            $decoded = json_decode((string) file_get_contents('php://input'), true);
            if (is_array($decoded)) {
                $data = $decoded + $data;
            }
        }
        return $data;
    }

    /**
     * Responde JSON e encerra. Mantém `success` como primeira chave do envelope.
     *
     * @param array<string, mixed> $data
     */
    public static function json(bool $success, array $data = [], int $status = 200): never
    {
        header('Content-Type: application/json; charset=UTF-8', true, $status);
        echo self::encode(['success' => $success] + $data);
        exit;
    }

    /**
     * JSON com < > & ' " em \uXXXX: seguro mesmo se o navegador tratar a resposta como HTML.
     *
     * @param array<string, mixed> $data
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function encode(array $data): string
    {
        return (string) json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    }

    /** Garante que a requisição é POST; caso contrário responde 405 e encerra. */
    public static function requirePost(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            self::json(false, ['message' => 'POST required.'], 405);
        }
    }

    /**
     * Normaliza o resultado de um método de Service para resposta JSON.
     *
     * @param array<string, mixed> $result
     */
    public static function respond(array $result): never
    {
        $status = (int) ($result['http'] ?? 200);
        unset($result['http']);
        $success = (bool) ($result['success'] ?? false);
        unset($result['success']);
        self::json($success, $result, $status);
    }
}
