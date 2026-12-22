<?php

namespace App\Tests\Config;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class DatabaseConfigTest extends KernelTestCase
{
    public function testTestsRunOnPostgresqlInTheTestDatabase(): void
    {
        $connection = static::getContainer()->get(Connection::class);

        $this->assertInstanceOf(PostgreSQLPlatform::class, $connection->getDatabasePlatform());
        // Jamais la base de développement : les fixtures la vident.
        $this->assertSame('app_test', $connection->fetchOne('SELECT current_database()'));
    }

    public function testServerVersionMatchesTheComposeImage(): void
    {
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');

        $dotenv = file_get_contents($projectDir.'/.env');
        $composeFile = file_get_contents($projectDir.'/compose.yaml');
        $this->assertIsString($dotenv);
        $this->assertIsString($composeFile);

        preg_match('/^DATABASE_URL=.*[?&]serverVersion=(\d+)/m', $dotenv, $env);
        preg_match('/image:\s*postgres:\$\{POSTGRES_VERSION:-(\d+)\}-alpine/', $composeFile, $compose);

        $this->assertNotEmpty($env, 'serverVersion introuvable dans .env.');
        $this->assertNotEmpty($compose, 'Image postgres introuvable dans compose.yaml.');
        $this->assertSame($compose[1], $env[1]);
    }
}
