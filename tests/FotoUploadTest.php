<?php

use PHPUnit\Framework\TestCase;

class FotoUploadTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/foto_test_' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    private function dataUri(string $ext, string $content): string
    {
        return 'data:image/' . $ext . ';base64,' . base64_encode($content);
    }

    /**
     * A reencodacao com GD e obrigatoria em producao (remove EXIF/metadados)
     * e a imagem Docker e o CI instalam a extensao (Dockerfile, tests.yml).
     * Sem GD o teste deve ser pulado, nao erro: em producao o codigo falha
     * fechado ("Falha ao processar imagem") de proposito.
     */
    private function requireGd(): void
    {
        if (!function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('Reencodacao de imagem requer a extensao GD (instale php-gd ou rode os testes via Docker/CI).');
        }
    }

    public function testSavesValidPngAndReturnsRelativePath(): void
    {
        $this->requireGd();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgQAYAAA4AAbGa6gYAAAAASUVORK5CYII=');
        $path = salvarFotoBase64($this->dataUri('png', $png), $this->tmpDir);

        $this->assertNotNull($path);
        $this->assertStringStartsWith('fotos_visitantes/', $path);
        $this->assertStringEndsWith('.png', $path);

        $absolute = $this->tmpDir . basename($path);
        $this->assertFileExists($absolute);
        // O conteudo e reencodado pelo GD (remove EXIF/metadados) e
        // continua sendo um PNG valido com as mesmas dimensoes.
        $stored = file_get_contents($absolute);
        $info = getimagesizefromstring($stored);
        $this->assertSame('image/png', $info['mime']);
        $this->assertSame(2, $info[0]);
        $this->assertSame(2, $info[1]);
    }

    public function testRejectsShellDisfarcedAsJpeg(): void
    {
        $fake = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01<?php system(\$_GET['cmd']); ?>";

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Conteudo de imagem invalido');
        salvarFotoBase64($this->dataUri('jpeg', $fake), $this->tmpDir);
    }

    public function testRejectsPolyglotJpegWithoutRealImageContent(): void
    {
        // JPEG magic bytes + PHP payload, mas sem estrutura de imagem valida
        $polyglot = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01<?php echo 'x'; ?>" . str_repeat("\x00", 200);

        $this->expectException(InvalidArgumentException::class);
        salvarFotoBase64($this->dataUri('jpeg', $polyglot), $this->tmpDir);
    }

    public function testRejectsExtensionMismatch(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgQAYAAA4AAbGa6gYAAAAASUVORK5CYII=');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Extensao de imagem nao confere com o conteudo');
        salvarFotoBase64($this->dataUri('jpg', $png), $this->tmpDir);
    }

    public function testRejectsInvalidBase64(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Falha ao decodificar imagem');
        salvarFotoBase64('data:image/png;base64,%%%invalido%%%', $this->tmpDir);
    }

    public function testRejectsUnsupportedType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tipo de imagem nao suportado');
        salvarFotoBase64($this->dataUri('svg', '<svg/>'), $this->tmpDir);
    }

    public function testRejectsOversizeImage(): void
    {
        $big = str_repeat("\x89PNG\r\n\x1a\n", (MAX_IMAGE_BYTES / 8) + 1);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Imagem excede o tamanho maximo de 5MB');
        salvarFotoBase64($this->dataUri('png', $big), $this->tmpDir);
    }

    public function testRejectsDataUriWithoutBase64Prefix(): void
    {
        $this->expectException(InvalidArgumentException::class);
        salvarFotoBase64('data:image/png,' . rawurlencode('lixo'), $this->tmpDir);
    }

    public function testEmptyInputReturnsNull(): void
    {
        $this->assertNull(salvarFotoBase64('', $this->tmpDir));
    }

    public function testGeneratedFilenameIsServerControlled(): void
    {
        $this->requireGd();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgQAYAAA4AAbGa6gYAAAAASUVORK5CYII=');
        $path = salvarFotoBase64($this->dataUri('png', $png), $this->tmpDir);

        $this->assertMatchesRegularExpression('#^fotos_visitantes/visitante_[0-9a-f]+\.[0-9a-f]+_[0-9]{10}\.png$#', $path);
        $this->assertStringNotContainsString('/../', $path);
    }

    public function testGerarPreviaFotoRedimensionaParaLarguraMaxima(): void
    {
        $this->requireGd();

        // 960x480 -> previa JPEG de 480x240 (o perfil user nunca recebe o original)
        $img = imagecreatetruecolor(960, 480);
        $red = imagecolorallocate($img, 255, 0, 0);
        imagefill($img, 0, 0, $red);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        $preview = gerarPreviaFoto($png);
        $this->assertNotNull($preview);
        $info = getimagesizefromstring((string) $preview);
        $this->assertSame('image/jpeg', $info['mime']);
        $this->assertSame(480, $info[0]);
        $this->assertSame(240, $info[1]);

        // Nunca amplia: imagem menor continua no tamanho original.
        $small = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgQAYAAA4AAbGa6gYAAAAASUVORK5CYII=');
        $previewSmall = gerarPreviaFoto((string) $small);
        $this->assertNotNull($previewSmall);
        $infoSmall = getimagesizefromstring((string) $previewSmall);
        $this->assertSame(2, $infoSmall[0]);
        $this->assertSame(2, $infoSmall[1]);
    }

    public function testResolveSafePhotoAcceptsFileInsidePhotosDirectory(): void
    {
        $file = $this->tmpDir . '/visitante_123.png';
        file_put_contents($file, 'test');

        $resolved = resolverFotoSegura('fotos_visitantes/visitante_123.png', $this->tmpDir);

        $this->assertSame(realpath($file), $resolved);
    }

    public function testResolveSafePhotoRejectsTraversalAndOutsidePaths(): void
    {
        $outside = dirname($this->tmpDir) . '/secret.png';
        file_put_contents($outside, 'test');

        $this->assertNull(resolverFotoSegura('fotos_visitantes/../secret.png', $this->tmpDir));
        $this->assertNull(resolverFotoSegura('public/imagens/avatar.png', $this->tmpDir));

        @unlink($outside);
    }
}