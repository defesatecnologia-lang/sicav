<?php

/**
 * Helpers de upload de fotos de visitantes
 *
 * Uso:
 *   require_once __DIR__ . '/foto_helpers.php';
 *   $fotoPath = salvarFotoBase64($data->foto, FOTOS_DIR);
 */

if (!defined('MAX_IMAGE_BYTES')) {
    define('MAX_IMAGE_BYTES', 5 * 1024 * 1024);
}

/**
 * @psalm-taint-escape file O caminho retornado foi validado contra traversal
 * e canonicalizado dentro do diretorio de fotos.
 */
function resolverFotoSegura(string $foto, string $fotosDir): ?string
{
    if (!preg_match('/\Afotos_visitantes\/[A-Za-z0-9._-]+\z/D', $foto)) {
        return null;
    }

    $rootReal = realpath($fotosDir);
    if ($rootReal === false) {
        return null;
    }

    $nomeArquivo = substr($foto, strlen('fotos_visitantes/'));
    $candidato = realpath(rtrim($rootReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $nomeArquivo);
    if ($candidato === false) {
        return null;
    }

    $prefixo = rtrim($rootReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (!str_starts_with($candidato, $prefixo)) {
        return null;
    }

    return $candidato;
}

/**
 * Previa reduzida da foto para o perfil `user`: reencoda em JPEG com largura
 * maxima de $maxWidth (so reduz, nunca amplia), fundo branco para PNG com
 * transparencia e sem metadados. O original em resolucao cheia so e servido
 * a supervisor/admin — a previa basta para conferir/reutilizar na portaria
 * e nao serve como download da foto original.
 */
function gerarPreviaFoto(string $bytes, int $maxWidth = 480): ?string
{
    if (!function_exists('imagecreatefromstring') || !function_exists('imagescale')) {
        return null;
    }

    $image = @imagecreatefromstring($bytes);
    if ($image === false) {
        return null;
    }

    $width = imagesx($image);

    $scaled = $width > $maxWidth ? @imagescale($image, $maxWidth) : $image;
    if ($scaled === false) {
        return null;
    }

    // JPEG nao tem alpha: projeta sobre fundo branco num canvas truecolor.
    // (GdImage: sem imagedestroy — deprecated no PHP 8.5, coleta por GC.)
    $canvas = imagecreatetruecolor(imagesx($scaled), imagesy($scaled));
    if ($canvas === false) {
        return null;
    }
    $white = imagecolorallocate($canvas, 255, 255, 255);
    if ($white !== false) {
        imagefill($canvas, 0, 0, $white);
    }
    imagecopy($canvas, $scaled, 0, 0, 0, 0, imagesx($scaled), imagesy($scaled));

    ob_start();
    $encoded = imagejpeg($canvas, null, 75);
    $preview = ob_get_clean();

    if (!$encoded || $preview === false || $preview === '') {
        return null;
    }

    return $preview;
}

function salvarFotoBase64(string $imageData, string $fotosDir): ?string
{
    if ($imageData === '') {
        return null;
    }

    if (!preg_match('/^data:image\/(\w+);base64,/', $imageData, $type)) {
        throw new InvalidArgumentException('Formato de imagem base64 invalido');
    }

    $decodedInput = substr($imageData, strpos($imageData, ',') + 1);
    $type = strtolower($type[1]);
    if (!in_array($type, ['jpg', 'jpeg', 'png', 'gif'], true)) {
        throw new InvalidArgumentException("Tipo de imagem nao suportado: {$type}");
    }

    $decoded = base64_decode($decodedInput, true);
    if ($decoded === false) {
        throw new InvalidArgumentException('Falha ao decodificar imagem');
    }
    if (strlen($decoded) > MAX_IMAGE_BYTES) {
        throw new InvalidArgumentException('Imagem excede o tamanho maximo de 5MB');
    }

    $imgInfo = @getimagesizefromstring($decoded);
    if ($imgInfo === false || empty($imgInfo['mime'])) {
        throw new InvalidArgumentException('Conteudo de imagem invalido');
    }
    // Limite de dimensoes/pixels: o tamanho em bytes sozinho nao impede uma
    // imagem pequena e altamente comprimida com dimensoes absurdas.
    $width = (int) $imgInfo[0];
    $height = (int) $imgInfo[1];
    if ($width <= 0 || $height <= 0 || $width > 8000 || $height > 8000 || ($width * $height) > 25000000) {
        throw new InvalidArgumentException('Imagem excede as dimensoes maximas permitidas');
    }
    $mimeToExt = [
        'image/jpeg' => 'jpeg',
        'image/png' => 'png',
        'image/gif' => 'gif',
    ];
    $realExt = $mimeToExt[strtolower((string) $imgInfo['mime'])] ?? null;
    if ($realExt === null) {
        throw new InvalidArgumentException('Tipo MIME de imagem nao suportado');
    }
    if ($realExt !== $type && !($realExt === 'jpeg' && $type === 'jpg')) {
        throw new InvalidArgumentException('Extensao de imagem nao confere com o conteudo');
    }

    // Reencodar pelo GD: remove EXIF/metadados embutidos (inclusive GPS) e
    // qualquer conteudo pendurado ao arquivo original.
    if (!function_exists('imagecreatefromstring')) {
        throw new InvalidArgumentException('Falha ao processar imagem');
    }
    $image = @imagecreatefromstring($decoded);
    if ($image === false) {
        throw new InvalidArgumentException('Conteudo de imagem invalido');
    }
    ob_start();
    $encoded = match ($realExt) {
        'jpeg' => imagejpeg($image, null, 90),
        'png' => imagepng($image, null, 6),
        default => imagegif($image),
    };
    $reencoded = ob_get_clean();
    if (!$encoded || $reencoded === false || $reencoded === '') {
        throw new InvalidArgumentException('Falha ao processar imagem');
    }
    if (strlen($reencoded) > MAX_IMAGE_BYTES) {
        throw new InvalidArgumentException('Imagem excede o tamanho maximo de 5MB');
    }
    $decoded = $reencoded;

    // Nome imprevisivel (CSPRNG): uniqid() deriva do microtime e e adivinhavel.
    $nomeArquivo = 'visitante_' . bin2hex(random_bytes(8)) . '.' . bin2hex(random_bytes(4)) . '_' . time() . '.' . $type;
    $caminhoCompleto = $fotosDir . $nomeArquivo;
    if (file_put_contents($caminhoCompleto, $decoded) === false) {
        throw new InvalidArgumentException('Falha ao salvar arquivo de imagem');
    }
    // Foto de visitante legivel apenas pelo dono do processo.
    @chmod($caminhoCompleto, 0600);

    return 'fotos_visitantes/' . $nomeArquivo;
}
