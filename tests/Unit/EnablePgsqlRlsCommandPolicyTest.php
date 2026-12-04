<?php

declare(strict_types=1);

namespace Sopheak\Core\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Sopheak\Core\Console\EnablePgsqlRlsCommand;
use Sopheak\Core\Tests\TestCase;

/**
 * The policy must treat an unset and an empty `app.tenant_id` alike: after any SET,
 * set_config or RESET, `current_setting(.., true)` is '' (not NULL), and casting '' to
 * bigint or uuid raises 22P02. Behaviour on a real database is in
 * tests/Integration/PostgresTenantContextIntegrationTest.php.
 */
class EnablePgsqlRlsCommandPolicyTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function castTypes(): array
    {
        return ['bigint' => ['bigint'], 'uuid' => ['uuid'], 'text' => ['text']];
    }

    #[DataProvider('castTypes')]
    public function test_the_policy_ignores_an_empty_setting_and_casts_only_a_value(string $cast): void
    {
        $statements = $this->statements('invoices', 'company_id', $cast);

        $this->assertCount(3, $statements);
        $this->assertSame('ALTER TABLE invoices ENABLE ROW LEVEL SECURITY;', $statements[0]);
        $this->assertSame('DROP POLICY IF EXISTS tenant_isolation ON invoices;', $statements[1]);
        $this->assertSame(
            "CREATE POLICY tenant_isolation ON invoices USING (NULLIF(current_setting('app.tenant_id', true), '') IS NULL"
            . " OR company_id = NULLIF(current_setting('app.tenant_id', true), '')::" . $cast . ');',
            $statements[2]
        );
    }

    public function test_the_policy_never_casts_the_raw_setting(): void
    {
        $policy = $this->statements('invoices', 'company_id', 'bigint')[2];

        $this->assertStringNotContainsString("current_setting('app.tenant_id', true)::", $policy);
    }

    /**
     * @return array<int, string>
     */
    private function statements(string $table, string $column, string $cast): array
    {
        $method = new ReflectionMethod(EnablePgsqlRlsCommand::class, 'buildStatements');

        return $method->invoke(new EnablePgsqlRlsCommand(), $table, $column, $cast);
    }
}
