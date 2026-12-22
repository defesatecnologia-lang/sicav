<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../scripts/purgar_visitantes.php';

class PurgarVisitantesTest extends TestCase
{
    private string|false $previousRetentionDays;

    protected function setUp(): void
    {
        $this->previousRetentionDays = getenv('VISITORPASS_VISITOR_RETENTION_DAYS');
    }

    protected function tearDown(): void
    {
        if ($this->previousRetentionDays === false) {
            putenv('VISITORPASS_VISITOR_RETENTION_DAYS');
        } else {
            putenv('VISITORPASS_VISITOR_RETENTION_DAYS=' . $this->previousRetentionDays);
        }
    }

    public function testParseArgsDefaultsToDryRun(): void
    {
        $this->assertSame(['apply' => false, 'days' => null], purgarVisitantesParseArgs(['purgar_visitantes.php']));
        $this->assertSame(['apply' => true, 'days' => 180], purgarVisitantesParseArgs(['x', '--apply', '--days=180']));
        $this->assertSame(['apply' => false, 'days' => 30], purgarVisitantesParseArgs(['x', '--days=30', '--dry-run']));
    }

    public function testParseArgsRejectsUnknownArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);
        purgarVisitantesParseArgs(['x', '--forca-tudo']);
    }

    public function testRetentionDaysDefaultsToDisabled(): void
    {
        putenv('VISITORPASS_VISITOR_RETENTION_DAYS');
        unset($_ENV['VISITORPASS_VISITOR_RETENTION_DAYS']);
        $this->assertSame(0, purgarVisitantesRetentionDays(null));

        putenv('VISITORPASS_VISITOR_RETENTION_DAYS=90');
        $this->assertSame(90, purgarVisitantesRetentionDays(null));
        $this->assertSame(7, purgarVisitantesRetentionDays(7));
    }
}
