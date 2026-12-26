<?php

require_once __DIR__ . '/../inc/api_bootstrap.php';
require_once __DIR__ . '/../inc/rate_limit.php';
require_once __DIR__ . '/../inc/foto_helpers.php';

$visitorId = isset($_GET['vid']) ? (int) $_GET['vid'] : 0;

// Sem sessao nem chega ao endpoint: registra a tentativa anonima (o
// apiRequireEndpointAccess abaixo responde 401 em seguida). Usuario
// autenticado (qualquer perfil) pode VISUALIZAR, mas o perfil `user`
// recebe apenas a previa reduzida — nunca o arquivo original.
if (!isset($_SESSION['usuario'])) {
    logEvent('VISITOR_PHOTO_ACCESS_DENIED', [
        'visitor_id' => $visitorId,
        'reason' => 'unauthenticated',
    ]);
}

apiRequireEndpointAccess();

try {
    $db = new database();
    enforceRateLimit($db, 'get_photo', 60, 60);
} catch (Throwable $e) {
    logApiException($e, ['context' => 'rate_limit']);
}

if ($visitorId <= 0) {
    serveDefaultAvatar();
    exit;
}

$isPreview = !userHasAccess('supervisor');

try {
    $db = new database();
    $result = $db->select("SELECT foto_caminho FROM visitorinfo WHERE id = :id", [':id' => $visitorId]);

    if ($result['status'] === 'success' && count($result['data']) > 0) {
        $foto = $result['data'][0]->foto_caminho ?? null;
        if ($foto) {
            $fotoPath = resolverFotoSegura((string) $foto, __DIR__ . '/../fotos_visitantes');
            if ($fotoPath !== null && is_file($fotoPath) && isValidImage($fotoPath)) {
                // Toda visualizacao de foto real fica na trilha de auditoria
                // (quem, nivel, IP, request_id e se foi previa ou original).
                logEvent('VISITOR_PHOTO_READ', [
                    'visitor_id' => $visitorId,
                    'photo_size' => $isPreview ? 'preview' : 'original',
                ]);

                if ($isPreview) {
                    $bytes = @file_get_contents($fotoPath);
                    $preview = $bytes !== false ? gerarPreviaFoto($bytes) : null;
                    if ($preview !== null) {
                        header('Content-Type: image/jpeg');
                        header('Content-Disposition: inline');
                        fotoResponseHeaders();
                        echo $preview;
                        exit;
                    }
                    // Sem GD nao ha como reduzir: nao entregar o original.
                    serveDefaultAvatar();
                    exit;
                }

                $ext = strtolower((string) pathinfo($fotoPath, PATHINFO_EXTENSION));
                header('Content-Type: ' . mapImageMimeByExtension($ext));
                header('Content-Disposition: inline');
                fotoResponseHeaders();
                readfile($fotoPath);
                exit;
            }
        }
    }
    serveDefaultAvatar();
} catch (Exception $e) {
    logApiException($e);
    serveDefaultAvatar();
}

function fotoResponseHeaders(): void
{
    // Foto e dado pessoal: nunca reutilizar de cache (navegador/proxy compartilhado).
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
}

function mapImageMimeByExtension(string $ext): string
{
    return match ($ext) {
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        default => 'image/jpeg',
    };
}

function isValidImage(string $path): bool
{
    $imgInfo = @getimagesize($path);
    return is_array($imgInfo) && !empty($imgInfo['mime']);
}

function serveDefaultAvatar(): void
{
    // Mesma URL de uma foto real: nao cachear para nao mascarar foto cadastrada depois.
    fotoResponseHeaders();
    $avatarPath = __DIR__ . '/../public/imagens/avatar.png';
    if (is_file($avatarPath) && isValidImage($avatarPath)) {
        header('Content-Type: image/png');
        readfile($avatarPath);
        return;
    }

    // Fallback sem dependencia de GD: 1x1 PNG transparente.
    header('Content-Type: image/png');
    echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl9xwAAAABJRU5ErkJggg==');
}
