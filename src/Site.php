<?php

declare(strict_types=1);

namespace Samwilson\Basildon;

use Addwiki\Mediawiki\Api\Client\Action\ActionApi;
use Addwiki\Mediawiki\Api\Client\Auth\UserAndPassword;
use Exception;
use GuzzleHttp\Client;
use Samwilson\Basildon\Command\BuildCommand;
use stdClass;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

use function file_exists;
use function file_get_contents;
use function is_dir;
use function is_object;
use function ltrim;
use function preg_match;
use function rtrim;
use function str_replace;
use function strlen;
use function substr;

use const DIRECTORY_SEPARATOR;

final class Site
{
    protected string $dir;

    /** @var stdClass|null Runtime cache for the site config. */
    protected ?stdClass $config = null;

    /** @var Page[]|null */
    protected ?array $pages = null;

    private ?ActionApi $wikimediaApi = null;

    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/');
    }

    /**
     * Get the top-level site directory.
     *
     * @return string Never with a trailing slash.
     */
    public function getDir(): string
    {
        return $this->dir;
    }

    /**
     * @return Page[] Array of Pages indexed by page ID.
     */
    public function getPages(): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }
        $finder = new Finder();
        $finder->files()
            ->in($this->getDir() . '/content')
            ->name('*' . $this->getExt());
        $pages = [];
        foreach ($finder as $file) {
            $idPath = substr($file->getPathname(), strlen($this->getDir() . '/content'), -strlen($this->getExt()));
            $id = str_replace(DIRECTORY_SEPARATOR, '/', $idPath);
            $page = new Page($this, $id);
            $pages[$page->getId()] = $page;
        }
        $this->pages = $pages;

        return $pages;
    }

    /**
     * @return Template[]
     */
    public function getTemplates(Database $db, string $prefix = ''): array
    {
        $templatesDir = $this->getDir() . '/templates';
        if (!is_dir($templatesDir)) {
            throw new Exception('Templates directory does not exist: ' . $templatesDir);
        }
        $finder = new Finder();
        $finder->files()
            ->in($templatesDir)
            ->path($prefix)
            ->name('*.twig');
        $templates = [];
        foreach ($finder as $file) {
            preg_match('/(.*)\.(.*)\.twig/', $file->getFilename(), $nameParts);
            $tplName = $file->getRelativePath() . '/' . $nameParts[1];
            $templates[] = new Template($db, $this, $tplName);
        }

        return $templates;
    }

    public function getConfig(): object
    {
        if (is_object($this->config)) {
            return $this->config;
        }

        // Load basildon.yaml
        $configFile = $this->getDir() . '/basildon.yaml';
        if (!file_exists($configFile)) {
            $config = new stdClass();
            $this->config = $config;

            return $config;
        }
        $configData = file_get_contents($configFile);

        // Also load basildon.local.yaml
        $configLocal = $this->getDir() . '/basildon.local.yaml';
        if (file_exists($configLocal)) {
            $configData .= file_get_contents($configLocal);
        }

        $config = Yaml::parse($configData, Yaml::PARSE_OBJECT_FOR_MAP);
        if ($config === null) {
            $config = new stdClass();
        }
        $this->config = $config;

        return $config;
    }

    /**
     * Get the filename extension used for content pages (inlcuding leading dot).
     * Will use what's defined in the site config key 'ext', or default to '.md'.
     */
    public function getExt(): string
    {
        $ext = $this->getConfig()->ext ?? null;
        if ($ext === null || $ext === '') {
            return '.md';
        }

        return '.' . ltrim($ext, '.');
    }

    public function getTitle(): string
    {
        $config = $this->getConfig();

        return $config->title ?? 'Untitled site';
    }

    /**
     * @return string The language code, or 'en' if none is specified in the site config.
     */
    public function getLang(): string
    {
        $config = $this->getConfig();

        return $config->lang ?? 'en';
    }

    public function getHttpClient(): Client
    {
        return new Client([
            'headers' => [
                'User-Agent' => 'Basildon https://basildon.samwilson.id.au - ' . $this->getTitle(),
            ],
            'cookies' => true,
        ]);
    }

    /**
     * @param string $apiUrl The URL to api.php for a MediaWiki wiki.
     */
    public function getWikimediaApi(string $apiUrl): ActionApi
    {
        if ($this->wikimediaApi !== null) {
            return $this->wikimediaApi;
        }
        $auth = null;
        if (isset($this->getConfig()->wikimedia->username) && isset($this->getConfig()->wikimedia->password)) {
            $config = $this->getConfig()->wikimedia;
            $auth = new UserAndPassword($config->username, $config->password);
            BuildCommand::writeln("Connecting to Wikimedia as {$config->username}");
        }
        $wikimediaApi = new ActionApi($apiUrl, $auth, $this->getHttpClient());
        $this->wikimediaApi = $wikimediaApi;

        return $wikimediaApi;
    }
}
