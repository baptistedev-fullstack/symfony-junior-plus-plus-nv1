<?php

namespace App\Tests\Docs;

use ApiPlatform\Test\ApiTestCase;

/**
 * La documentation de formation reste fidèle au projet : fichiers présents, liens et ancres valides, tables, versions
 * et routes identiques au code. Seul le test des routes démarre l'application, pour lire le document OpenAPI généré.
 */
final class DocsConsistencyTest extends ApiTestCase
{
    private const string ROOT = __DIR__.'/../..';

    public function testRequiredDocsExist(): void
    {
        foreach (['README.md', 'docs/arborescence.md', 'docs/versions.md', 'docs/base-de-donnees.md', 'docs/docker.md', 'docs/ci-cd.md', 'docs/api.md', 'docs/formations/index.md'] as $file) {
            self::assertFileExists(self::ROOT.'/'.$file);
        }
    }

    public function testDatabaseDocDescribesEveryTable(): void
    {
        $markdown = $this->read('docs/base-de-donnees.md');

        self::assertMatchesRegularExpression('/^```mermaid\s*\n\s*erDiagram\b/m', $markdown, 'base-de-donnees.md doit contenir un diagramme Mermaid erDiagram.');

        $tables = [
            'user' => ['id', 'email', 'roles', 'password', 'created_at'],
            'category' => ['id', 'name', 'slug'],
            'product' => ['id', 'name', 'description', 'price_cents', 'stock', 'category_id', 'created_at', 'updated_at'],
            'favorite' => ['id', 'owner_id', 'product_id', 'created_at'],
            'refresh_tokens' => ['id', 'refresh_token', 'username', 'valid', 'family', 'family_valid'],
        ];
        foreach ($tables as $table => $columns) {
            // Le bloc « table { ... } » du diagramme : une colonne citée pour une autre table ne compte pas.
            self::assertSame(1, preg_match(sprintf('/^\s*%s \{\n(.*?)^\s*\}/ms', $table), $markdown, $block), sprintf('base-de-donnees.md doit décrire la table %s.', $table));
            foreach ($columns as $column) {
                self::assertMatchesRegularExpression(sprintf('/\s%s(\s|$)/m', $column), $block[1], sprintf('La table %s doit citer la colonne %s.', $table, $column));
            }
        }
    }

    public function testRelativeLinksResolve(): void
    {
        $checked = 0;
        $broken = [];
        foreach ($this->markdownFiles() as $file) {
            foreach ($this->relativeLinks($file) as $link) {
                ++$checked;
                if (null === $this->resolve($file, $link)) {
                    $broken[] = $this->fromRoot($file).' -> '.$link;
                }
            }
        }

        self::assertGreaterThan(0, $checked, 'Aucun lien relatif trouvé.');
        self::assertSame([], $broken, 'Liens relatifs cassés.');
    }

    public function testDocsHideLocalPathsAndRealAddresses(): void
    {
        $found = [];
        foreach ([...$this->markdownFiles(), self::ROOT.'/AGENTS.md'] as $file) {
            $content = (string) file_get_contents($file);
            if (str_contains($content, '/Users/')) {
                $found[] = $this->fromRoot($file).' : chemin /Users/';
            }
            // Un domaine sans point, comme dans « when@test », n'est pas une adresse.
            preg_match_all('/[\w.%+-]+@([\w-]+(?:\.[\w-]+)+)/u', $content, $matches);
            foreach (array_unique($matches[1]) as $domain) {
                if (!\in_array(strtolower($domain), ['example.com', 'example.org'], true)) {
                    $found[] = $this->fromRoot($file).' : adresse en @'.$domain;
                }
            }
        }

        self::assertSame([], $found, 'Chemin local ou adresse email réelle dans la doc.');
    }

    public function testAnchorsPointToAnExistingHeading(): void
    {
        $checked = 0;
        $broken = [];
        foreach ($this->markdownFiles() as $file) {
            foreach ($this->relativeLinks($file, withInternalAnchors: true) as $link) {
                [$path, $anchor] = explode('#', $link, 2) + [1 => ''];
                $target = '' === $path ? $file : \dirname($file).'/'.$path;
                if ('' === $anchor || !str_ends_with($target, '.md')) {
                    continue;
                }
                ++$checked;
                if (!\in_array($anchor, $this->anchors($target), true)) {
                    $broken[] = $this->fromRoot($file).' -> '.$link;
                }
            }
        }

        self::assertGreaterThan(0, $checked, 'Aucune ancre trouvée.');
        self::assertSame([], $broken, 'Ancres sans titre correspondant.');
    }

    public function testEveryConceptFileLinksToProjectCode(): void
    {
        $files = glob(self::ROOT.'/docs/formations/0*.md') ?: [];
        self::assertCount(8, $files);

        foreach ($files as $file) {
            $targets = array_map(fn (string $link): ?string => $this->resolve($file, $link), $this->relativeLinks($file));
            $codeLinks = array_filter($targets, static fn (?string $target): bool => null !== $target
                && 'README.md' !== $target
                && !str_starts_with($target, 'docs/'));

            self::assertNotEmpty($codeLinks, $this->fromRoot($file).' ne renvoie vers aucun fichier du projet.');
        }
    }

    public function testVersionsMatchLockFile(): void
    {
        $versions = $this->read('docs/versions.md');
        $composer = json_decode($this->read('composer.json'), true, flags: \JSON_THROW_ON_ERROR);
        $lock = json_decode($this->read('composer.lock'), true, flags: \JSON_THROW_ON_ERROR);

        $locked = array_column([...$lock['packages'], ...$lock['packages-dev']], 'version', 'name');
        $direct = array_keys([...$composer['require'], ...$composer['require-dev']]);
        $packages = array_filter($direct, static fn (string $name): bool => str_contains($name, '/'));
        self::assertNotEmpty($packages);

        foreach ($packages as $package) {
            self::assertArrayHasKey($package, $locked);
            self::assertVersionRow($package, $locked[$package], $versions);
        }

        // La base est épinglée par digest ; son étiquette, qui donne les versions, est écrite en commentaire au-dessus.
        $dockerfile = $this->read('Dockerfile');
        self::assertMatchesRegularExpression('/^FROM dunglas\/frankenphp@sha256:[0-9a-f]{64}$/m', $dockerfile);
        self::assertSame(1, preg_match('/^# dunglas\/frankenphp:([\d.]+)-php([\d.]+)-/m', $dockerfile, $image));
        self::assertVersionRow('FrankenPHP', $image[1], $versions);
        self::assertVersionRow('PHP', $image[2], $versions);
        self::assertVersionRow('Symfony', $composer['extra']['symfony']['require'], $versions);

        self::assertSame(1, preg_match('/^\s*image:\s*postgres:\$\{POSTGRES_VERSION:-([\d.]+)\}-/m', $this->read('compose.yaml'), $postgres));
        self::assertVersionRow('PostgreSQL', $postgres[1], $versions);
    }

    /**
     * Le tableau des routes de docs/api.md et le document OpenAPI qu'API Platform génère décrivent les mêmes
     * opérations : une route du tableau absente du document est une erreur de la doc, une opération du document
     * absente du tableau un oubli.
     */
    public function testApiTableMatchesTheGeneratedOpenApiDocument(): void
    {
        preg_match_all('/^\|\s*`(GET|POST|PUT|PATCH|DELETE)`\s*\|\s*`(\/[^`]*)`\s*\|/m', $this->read('docs/api.md'), $rows, \PREG_SET_ORDER);
        $table = array_map(static fn (array $row): string => $row[1].' '.$row[2], $rows);
        self::assertNotEmpty($table, 'docs/api.md doit lister les routes dans un tableau : | `GET` | `/api/products` | … |');

        $document = static::createClient()->request('GET', '/api/docs.jsonopenapi', ['headers' => ['Accept' => 'application/vnd.openapi+json']])->toArray();
        self::assertIsArray($document['paths'] ?? null);
        $documented = [];
        foreach ($document['paths'] as $path => $operations) {
            self::assertIsArray($operations);
            foreach (array_intersect(array_keys($operations), ['get', 'post', 'put', 'patch', 'delete']) as $method) {
                $documented[] = strtoupper($method).' '.$path;
            }
        }

        self::assertSame([], array_values(array_diff($table, $documented)), 'Routes de docs/api.md absentes du document OpenAPI généré.');
        self::assertSame([], array_values(array_diff($documented, $table)), 'Opérations du document OpenAPI généré absentes du tableau de docs/api.md.');
        self::assertCount(\count($table), array_unique($table), 'Une route est en double dans docs/api.md.');
    }

    /**
     * Cherche une ligne de tableau : le nom et la version doivent être sur la même ligne.
     */
    private static function assertVersionRow(string $name, string $version, string $markdown): void
    {
        $row = sprintf('/^\|\s*`?%s`?\s*\|\s*`?%s`?\s*\|/m', preg_quote($name, '/'), preg_quote($version, '/'));

        self::assertMatchesRegularExpression($row, $markdown, sprintf('versions.md doit indiquer %s en version %s.', $name, $version));
    }

    /**
     * @return list<string>
     */
    private function markdownFiles(): array
    {
        $files = [self::ROOT.'/README.md'];
        if (!is_dir(self::ROOT.'/docs')) {
            return $files;
        }

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/docs', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ('md' === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * Renvoie les cibles des liens Markdown, sans les URL absolues. Les ancres de la page même (« #titre ») sont sur demande.
     *
     * @return list<string>
     */
    private function relativeLinks(string $file, bool $withInternalAnchors = false): array
    {
        // [^)\n \t] et non \s : après un setlocale() d'un autre test, \s reconnaît l'octet 0xA0, qui coupe un lien contenant « à ».
        preg_match_all('/\]\(([^)\n \t]*)[^)]*\)/', $this->withoutFences($file), $matches);

        $links = [];
        foreach ($matches[1] as $target) {
            if (!preg_match('#^https?://#', $target) && ($withInternalAnchors || !str_starts_with($target, '#'))) {
                $links[] = $target;
            }
        }

        return $links;
    }

    /**
     * Les ancres que GitHub donne aux titres : minuscules, accents gardés, ponctuation retirée, espaces en tirets.
     * Un titre répété reçoit « -1 », puis « -2 ».
     *
     * @return list<string>
     */
    private function anchors(string $file): array
    {
        preg_match_all('/^#{1,6} +(.+)$/m', $this->withoutFences($file), $matches);

        $anchors = [];
        $seen = [];
        foreach ($matches[1] as $heading) {
            $text = self::replace('/\[([^\]]*)\]\([^)]*\)/', '$1', trim($heading));
            $anchor = str_replace(' ', '-', self::replace('/[^\p{L}\p{M}\p{N}_ -]/u', '', mb_strtolower($text)));
            $count = $seen[$anchor] ?? 0;
            $seen[$anchor] = $count + 1;
            $anchors[] = 0 === $count ? $anchor : $anchor.'-'.$count;
        }

        return $anchors;
    }

    /**
     * preg_replace() rend null si l'expression échoue (UTF-8 invalide, par exemple) : le test doit alors échouer.
     */
    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        $result = preg_replace($pattern, $replacement, $subject);
        self::assertIsString($result, sprintf('Expression %s en échec sur « %s ».', $pattern, $subject));

        return $result;
    }

    /**
     * Le texte sans les blocs de code, y compris ceux d'une liste, qui sont en retrait.
     */
    private function withoutFences(string $file): string
    {
        return is_file($file) ? self::replace('/^ *```.*?^ *```/ms', '', self::contents($file)) : '';
    }

    /**
     * Renvoie le chemin de la cible depuis la racine, ou null si elle n'existe pas dans le projet.
     */
    private function resolve(string $file, string $link): ?string
    {
        $target = strtok($link, '#');
        $path = false === $target ? false : realpath(dirname($file).'/'.$target);
        if (false === $path) {
            return null;
        }

        $root = self::root();
        if ($path !== $root && !str_starts_with($path, $root.'/')) {
            return null;
        }

        return substr($path, strlen($root) + 1);
    }

    private function fromRoot(string $file): string
    {
        return substr(realpath($file) ?: $file, strlen(self::root()) + 1);
    }

    private function read(string $file): string
    {
        return file_exists(self::ROOT.'/'.$file) ? self::contents(self::ROOT.'/'.$file) : '';
    }

    private static function contents(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents, sprintf('Lecture impossible : %s.', $path));

        return $contents;
    }

    private static function root(): string
    {
        $root = realpath(self::ROOT);
        self::assertIsString($root, 'La racine du projet est introuvable.');

        return $root;
    }
}
