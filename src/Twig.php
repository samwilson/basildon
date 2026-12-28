<?php

declare(strict_types=1);

namespace Samwilson\Basildon;

use Addwiki\Mediawiki\Api\Client\Action\Request\ActionRequest;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\SvgWriter;
use Exception;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\RequestOptions;
use League\CommonMark\Environment\Environment as CommonMarkEnvironment;
use League\CommonMark\Event\DocumentPreRenderEvent;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\Footnote\FootnoteExtension;
use League\CommonMark\Extension\InlinesOnly\InlinesOnlyExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;
use OutOfBoundsException;
use Psr\Cache\CacheItemPoolInterface;
use Samwilson\Basildon\Command\CommandBase;
use Samwilson\Basildon\CommonMark\HeadingOffsetExtension;
use Samwilson\CommonMarkLatex\LatexRendererExtension;
use Samwilson\CommonMarkShortcodes\Shortcode;
use Samwilson\CommonMarkShortcodes\ShortcodeExtension;
use Samwilson\PhpFlickr\PhotosApi;
use Samwilson\PhpFlickr\PhpFlickr;
use SimplePie\Item;
use SimplePie\SimplePie;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mime\MimeTypes;
use Throwable;
use Twig\Error\Error;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

use function array_merge;
use function array_shift;
use function basename;
use function copy;
use function count;
use function date_create;
use function dirname;
use function explode;
use function file_exists;
use function filesize;
use function fopen;
use function is_array;
use function is_file;
use function json_decode;
use function md5;
use function parse_url;
use function pathinfo;
use function preg_match;
use function preg_replace;
use function realpath;
use function rename;
use function str_repeat;
use function str_replace;
use function strlen;
use function substr;
use function trim;
use function unlink;

use const PATHINFO_EXTENSION;
use const PHP_URL_HOST;

final class Twig extends AbstractExtension
{
    protected Database $db;

    protected Site $site;

    protected Page $page;

    protected MimeTypes $mimeTypes;

    /** @var mixed[] Runtime cache of API-retrieved info. */
    protected static array $data = [
        'commons' => [],
        'wikidata' => [],
        'flickr' => [],
        'json' => [],
        'xml' => [],
    ];

    public function __construct(Database $db, Site $site, Page $page)
    {
        $this->db = $db;
        $this->site = $site;
        $this->page = $page;
        $this->mimeTypes = new MimeTypes();
    }

    /**
     * @return TwigFilter[]
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('basename', 'basename'),
            new TwigFilter('dirname', 'dirname'),
            new TwigFilter('md2html', [$this, 'filterMarkdownToHtml']),
            new TwigFilter('md2html_inline', [$this, 'filterMarkdownToHtmlInline']),
            new TwigFilter('md2latex', [$this, 'filterMarkdownToLatex']),
            new TwigFilter('md2latex_inline', [$this, 'filterMarkdownToLatexInline']),
        ];
    }

    /**
     * @return TwigFunction[]
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('instanceof', [$this, 'functionInstanceof']),
            new TwigFunction('date', 'date'),
            new TwigFunction('date_create', [$this, 'functionDateCreate']),
            new TwigFunction('strtotime', 'strtotime'),
            new TwigFunction('json_decode', 'json_decode'),
            new TwigFunction('cancel', [$this, 'functionCancel']),
            new TwigFunction('get_json', [$this, 'functionGetJson']),
            new TwigFunction('get_feeds', [$this, 'functionGetFeeds']),
            new TwigFunction('get_xml', [$this, 'functionGetXml']),
            new TwigFunction('tex_url', [$this, 'functionTexUrl']),
            new TwigFunction('wikidata', [$this, 'functionWikidata']),
            new TwigFunction('commons', [$this, 'functionCommons']),
            new TwigFunction('wikipedia', [$this, 'functionWikipedia']),
            new TwigFunction('wikidata_query', [$this, 'functionWikidataQuery']),
            new TwigFunction('commons_query', [$this, 'functionCommonsQuery']),
            new TwigFunction('flickr', [$this, 'functionFlickr']),
            new TwigFunction('qrcode', [$this, 'functionQrCode']),
        ];
    }

    public function filterMarkdownToHtml(?string $input, int $headingOffset = 0, ?string $pageId = null): string
    {
        if ($input === null || $input === '') {
            return '';
        }
        $environment = $this->getCommonMarkEnvironment('html', $headingOffset, $pageId);
        $environment->addExtension(new CommonMarkCoreExtension());
        $converter = new MarkdownConverter($environment);

        return $converter->convert($input)->getContent();
    }

    public function filterMarkdownToHtmlInline(?string $input, int $headingOffset = 0, ?string $pageId = null): string
    {
        if ($input === null || $input === '') {
            return '';
        }
        $environment = $this->getCommonMarkEnvironment('html', $headingOffset, $pageId);
        $environment->addExtension(new InlinesOnlyExtension());
        $converter = new MarkdownConverter($environment);

        return trim($converter->convert($input)->getContent());
    }

    public function filterMarkdownToLatex(?string $input, int $headingOffset = 0, ?string $pageId = null): string
    {
        if ($input === null || $input === '') {
            return '';
        }
        $environment = $this->getCommonMarkEnvironment('tex', $headingOffset, $pageId);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new LatexRendererExtension());
        $environment->addEventListener(DocumentPreRenderEvent::class, function (DocumentPreRenderEvent $event): void {
            $filesystem = new Filesystem();
            foreach ($event->getDocument()->iterator() as $node) {
                if (!$node instanceof Image) {
                    continue;
                }
                if (substr($node->getUrl(), 0, 4) === 'http') {
                    // Absolute URLs.
                    $node->setUrl($this->functionTexUrl($node->getUrl()));
                } else {
                    // Relative URLs.
                    $dirname = dirname($node->getUrl());
                    $filename = basename($node->getUrl());
                    $pageDir = dirname($this->page->getId());
                    $pathTex = $this->site->getDir() . '/cache/tex' . $pageDir;
                    $pathContent = realpath($this->site->getDir() . '/content' . $pageDir . '/' . $dirname);
                    $pathContentFull = $pathContent . '/' . $filename;
                    if (!is_file($pathContentFull)) {
                        throw new Exception("Unable to find image: $pathContentFull");
                    }
                    $path = $filesystem->makePathRelative($pathContent, $pathTex) . $filename;
                    $node->setUrl($path);
                }
            }
        });
        $converter = new MarkdownConverter($environment);

        return $converter->convert($input)->getContent();
    }

    public function filterMarkdownToLatexInline(?string $input, int $headingOffset = 0, ?string $pageId = null): string
    {
        if ($input === null || $input === '') {
            return '';
        }
        $environment = $this->getCommonMarkEnvironment('tex', $headingOffset, $pageId);
        $environment->addExtension(new LatexRendererExtension());
        $environment->addExtension(new InlinesOnlyExtension());
        $converter = new MarkdownConverter($environment);

        return trim($converter->convert($input)->getContent());
    }

    public function functionCancel(string $msg): void
    {
        throw new Error("Template rendering cancelled: $msg");
    }

    public function functionDateCreate(
        string|DateTimeInterface $dateTime,
        string|DateTimeZone $timezone = 'Z',
    ): DateTime {
        if ($timezone === '') {
            $timezone = 'Z';
        }
        if (!$timezone instanceof DateTimeZone) {
            $timezone = new DateTimeZone($timezone);
        }
        if ($dateTime instanceof DateTimeImmutable) {
            $dateTime = DateTime::createFromImmutable($dateTime);
        }
        if (!$dateTime instanceof DateTime) {
            $dateTime = date_create($dateTime);
        }
        $dateTime->setTimezone($timezone);

        return $dateTime;
    }

    public function functionInstanceof(mixed $a, string $b): bool
    {
        return $a instanceof $b;
    }

    /**
     * Download the remote file to a local path inside the tex/ directory, and return that path.
     *
     * @return string Full filesystem path to the downloaded file.
     */
    public function functionTexUrl(string $url): string
    {
        // Set up file and directory names.
        $hash = md5($url);
        $cache = $this->getCachePool('file_types');
        $cacheItem = $cache->getItem($hash);
        if (!$cacheItem->isHit()) {
            $typeResponse = $this->site->getHttpClient()->head($url)->getHeader('Content-Type')[0] ?? null;
            if ($typeResponse !== null) {
                $extension = $this->mimeTypes->getExtensions($typeResponse)[0] ?? null;
            }
            if (!isset($extension)) {
                $extension = pathinfo($url, PATHINFO_EXTENSION);
            }
            $cacheItem->set($extension);
            $cache->save($cacheItem);
        } else {
            $extension = $cacheItem->get();
        }
        $filename = $hash . '.' . $extension;
        $outputFilepath = $this->site->getDir() . '/cache/tex/_urls/' . $filename;

        // Download the file if it doesn't exist.
        if (!file_exists($outputFilepath)) {
            CommandBase::writeln('TeX file download: ' . basename($url));
            Util::mkdir(dirname($outputFilepath));

            $outputFilepathTmp = $outputFilepath . '.part';
            try {
                $this->site->getHttpClient()->get($url, [RequestOptions::SINK => fopen($outputFilepathTmp, 'w+')]);
                if (
                    !file_exists($outputFilepathTmp)
                    || filesize($outputFilepathTmp) === false
                    || filesize($outputFilepathTmp) === 0
                ) {
                    throw new Exception('File not downloaded');
                }
                // Rename the temporary file into place.
                if (!rename($outputFilepathTmp, $outputFilepath)) {
                    throw new Exception("Rename of $outputFilepathTmp failed");
                }
            } catch (Throwable $exception) {
                if (file_exists($outputFilepathTmp)) {
                    unlink($outputFilepathTmp);
                }

                throw new Exception("Unable to download $url -- " . $exception->getMessage());
            }
        }

        // Return the relative path to the downloaded file.
        $depth = count(explode('/', $this->page->getId()));

        return str_repeat('../', $depth - 2) . '_urls/' . $filename;
    }

    /**
     * @return mixed[]
     */
    public function functionWikidata(string $wikidataId): array
    {
        if (isset(self::$data['wikidata'][$wikidataId])) {
            return self::$data['wikidata'][$wikidataId];
        }
        $cache = $this->getCachePool('wikidata');
        $cacheItem = $cache->getItem('wikidata' . $wikidataId);
        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }
        $api = $this->site->getWikimediaApi('https://www.wikidata.org/w/api.php');
        $request = ActionRequest::simpleGet('wbgetentities')
            ->setParam('ids', $wikidataId);
        CommandBase::writeln('Wikidata fetch info: ' . $wikidataId);
        $result = $api->request($request);
        self::$data['wikidata'][$wikidataId] = $result['entities'][$wikidataId];
        $cacheItem->set(self::$data['wikidata'][$wikidataId]);
        $cache->save($cacheItem);

        return self::$data['wikidata'][$wikidataId];
    }

    /**
     * @return string[][]
     */
    public function functionWikidataQuery(string $sparql, string $endpoint = 'query.wikidata.org'): array
    {
        $wikidataQuery = new WikidataQuery($sparql, $this->site->getHttpClient(), $endpoint);

        return $wikidataQuery->fetch();
    }

    /**
     * https://commons.wikimedia.org/wiki/Commons:SPARQL_query_service/API_endpoint
     *
     * @return string[][]
     */
    public function functionCommonsQuery(string $sparql): array
    {
        $cache = $this->getCachePool('commons_query');
        $cacheItem = $cache->getItem('commons_query_' . md5($sparql));
        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }
        $config = $this->site->getConfig();
        if (!isset($config->wikimedia->wcqs_auth_token) || !$config->wikimedia->wcqs_auth_token) {
            throw new Exception(
                'You must set `wikimedia.wcqs_auth_token` in the `basildon.local.json` file.'
                . ' See https://w.wiki/9jke for how to retrieve the value for it.',
            );
        }
        $cookie = new SetCookie([
            'Name' => 'wcqsOauth',
            'Value' => $config->wikimedia->wcqs_auth_token,
            'Domain' => 'commons-query.wikimedia.org',
        ]);
        $requestOptions = [
            'query' => [
                'format' => 'json',
                'query' => $sparql,
            ],
            'cookies' => new CookieJar(true, [$cookie]),
        ];
        $url = 'https://commons-query.wikimedia.org/sparql';
        $response = $this->site->getHttpClient()->request('GET', $url, $requestOptions);
        $json = $response->getBody()->getContents();
        $data = json_decode($json, true);
        $out = [];
        foreach ($data['results']['bindings'] ?? [] as $binding) {
            $row = [];
            foreach ($binding as $name => $b) {
                $row[$name] = $b['value'];
            }
            $out[] = $row;
        }
        $cacheItem->set($out);
        $cache->save($cacheItem);

        return $out;
    }

    /**
     * @return mixed[]
     */
    public function functionFlickr(string $photoId): array
    {
        if (isset(self::$data['flickr'][$photoId])) {
            return self::$data['flickr'][$photoId];
        }
        $config = $this->site->getConfig()->flickr;
        $flickr = new PhpFlickr($config->api_key, $config->api_secret);
        $cache = $this->getCachePool('flickr');
        $cacheVersion = 2;
        $cacheItem = $cache->getItem('flickr' . $photoId . '_' . $cacheVersion);
        if ($cacheItem->isHit()) {
            self::$data['flickr'][$photoId] = $cacheItem->get();
        } else {
            $flickr->setCache($cache);
            $shortUrl = $flickr->urls()->getShortUrl($photoId);
            CommandBase::writeln("Flickr fetch info: $photoId $shortUrl");
            $info = $flickr->photos()->getInfo($photoId);
            self::$data['flickr'][$photoId] = [
                'id' => $info['id'],
                'title' => $info['title'],
                'description' => $info['description'],
                'urls' => [
                    'photopage' => $info['urls']['url'][0]['_content'],
                    'short' => $shortUrl,
                    'medium_image' => $flickr->urls()->getImageUrl($info, PhotosApi::SIZE_MEDIUM_800),
                ],
                'dates' => $info['dates'],
                'owner' => $info['owner'],
                'license' => $flickr->photosLicenses()->getInfo()[$info['license']],
                'largest_size' => $flickr->photos()->getLargestSize($photoId),
            ];
            $cacheItem->set(self::$data['flickr'][$photoId]);
            $cache->save($cacheItem);
        }

        return self::$data['flickr'][$photoId];
    }

    /**
     * @return mixed[]
     */
    public function functionCommons(string $filename, ?int $pageNum = null, ?int $width = 960): array
    {
        $cacheKeyVersion = 2;
        $urlWidth = $width > 0 ? $width : 960;
        $cacheKey = md5("commons - $filename - $pageNum - $urlWidth - $cacheKeyVersion");
        if (isset(self::$data['commons'][$cacheKey])) {
            return self::$data['commons'][$cacheKey];
        }
        $cache = $this->getCachePool('commons');
        $cacheItem = $cache->getItem($cacheKey);
        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }
        $api = $this->site->getWikimediaApi('https://commons.wikimedia.org/w/api.php');
        $params = [
            'prop' => 'imageinfo',
            'iiprop' => 'url',
            'iiurlwidth' => $urlWidth,
            'titles' => 'File:' . $filename,
            'redirects' => true,
        ];
        if ($pageNum !== null) {
            $params['iiurlparam'] = "page$pageNum-{$urlWidth}px";
        }
        $fileInfoResponse = $api->request(ActionRequest::simpleGet('query', $params));
        $fileInfo = array_shift($fileInfoResponse['query']['pages']);
        if (!isset($fileInfo['pageid'])) {
            throw new Exception('Commons file does not exist: ' . $filename);
        }
        CommandBase::writeln("Commons fetch info: $filename");
        $mediaInfoResponse = $api->request(ActionRequest::simpleGet('wbgetentities')
            ->addParams(['ids' => 'M' . $fileInfo['pageid']]));
        $mediaInfo = array_shift($mediaInfoResponse['entities']);
        self::$data['commons'][$cacheKey] = array_merge($fileInfo, $mediaInfo);
        $cacheItem->set(self::$data['commons'][$cacheKey]);
        $cache->save($cacheItem);

        return self::$data['commons'][$cacheKey];
    }

    public function functionWikipedia(string $lang, string $articleTitle): string
    {
        $url = "https://$lang.wikipedia.org/api/rest_v1/page/summary/" . str_replace(' ', '_', $articleTitle);
        $response = $this->functionGetJson($url);
        if (!isset($response['extract_html'])) {
            throw new Exception("Unable to get extract of Wikipedia article: $articleTitle");
        }

        return $response['extract_html'];
    }

    /**
     * @return mixed[]
     */
    public function functionGetJson(?string $url): array
    {
        if ($url === null || $url === '') {
            return [];
        }
        $json = json_decode($this->getJsonOrXml('json', $url), true);
        if ($json === null) {
            throw new Exception("Unable to decode JSON from $url");
        }

        return $json;
    }

    /**
     * @return mixed[]
     */
    public function functionGetXml(?string $url): array
    {
        if ($url === null || $url === '') {
            return [];
        }

        return Util::xmlToArray($this->getJsonOrXml('xml', $url));
    }

    /**
     * @param string|string[] $feedUrls
     *
     * @return ?Item[]
     */
    public function functionGetFeeds(string|array $feedUrls): ?array
    {
        if (!is_array($feedUrls)) {
            $feedUrls = [$feedUrls];
        }
        $simplePies = [];
        foreach ($feedUrls as $feedUrl) {
            $simplePie = new SimplePie();
            $simplePie->set_cache(new Psr16Cache($this->getCachePool('feeds')));
            $simplePie->set_feed_url($feedUrl);
            $simplePie->init();
            $simplePies[] = $simplePie;
        }

        return SimplePie::merge_items($simplePies);
    }

    /**
     * @return string Relative URL string, of the form '/qrcodes/hash.svg'.
     */
    public function functionQrCode(string $text): string
    {
        $qrFilename = md5($text) . '.svg';
        $assetPath = '/qrcodes/' . $qrFilename;
        $filePath = $this->site->getDir() . '/output' . $assetPath;
        $cachePath = $this->site->getDir() . '/cache/qrcodes/' . $qrFilename;
        // If it's already been used in this run, nothing neds to be done.
        if (file_exists($filePath)) {
            return $assetPath;
        }
        // Create the required directories.
        Util::mkdir(dirname($cachePath));
        Util::mkdir(dirname($filePath));
        // If it's already cached, copy it to output and use it.
        if (file_exists($cachePath)) {
            copy($cachePath, $filePath);

            return $assetPath;
        }
        // Create cached file.
        Builder::create()
            ->writer(new SvgWriter())
            ->data($text)
            ->build()
            ->saveToFile($cachePath);
        // Copy it to output.
        copy($cachePath, $filePath);

        return $assetPath;
    }

    /**
     * Escape a TeX string.
     *
     * @param string|null $string The string to escape.
     * @param string $charset The charset of the string. Not used.
     */
    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed
    public function escapeTex(?string $string = '', string $charset = 'utf-8'): string
    {
        if ($string === null) {
            return '';
        }
        $pat = [
            '/\\\(\s)/',
            '/\\\(\S)/',
            '/&/',
            '/%/',
            '/\$/',
            '/>>/',
            '/_/',
            '/\^/',
            '/#/',
            '/"(\s)/',
            '/"(\S)/',
        ];
        $rep = [
            '\textbackslash\ $1',
            '\textbackslash $1',
            '\&',
            '\%',
            '\textdollar ',
            '\textgreater\textgreater ',
            '\_',
            '\^',
            '\#',
            '\textquotedbl\ $1',
            '\textquotedbl $1',
        ];

        return preg_replace($pat, $rep, $string);
    }

    /**
     * Escape a CSV cell value by wrapping it in quotes if required, and escaping double-quotes.
     *
     * @param string|null $string The string to escape.
     * @param string $charset The charset of the string. Not used.
     */
    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed
    public function escapeCsv(?string $string = '', string $charset = 'utf-8'): string
    {
        if ($string === null) {
            return '';
        }
        $out = str_replace('"', '""', $string);
        if (preg_match("/[,\"\r\n]/", $out)) {
            $out = '"' . $out . '"';
        }

        return $out;
    }

    private function getCommonMarkEnvironment(
        string $format,
        int $headingOffset,
        ?string $pageId,
    ): CommonMarkEnvironment {
        $shortcodes = [];
        foreach ($this->site->getTemplates($this->db, 'shortcodes') as $shortcodeTemplate) {
            $shortcodeName = substr($shortcodeTemplate->getName(), strlen('shortcodes/'));
            $page = $this->page;
            if ($pageId !== null) {
                if (!isset($this->site->getPages()[$pageId])) {
                    throw new OutOfBoundsException("Page does not exist: $pageId");
                }
                $page = $this->site->getPages()[$pageId];
            }
            $shortcodes[$shortcodeName] = static function (
                Shortcode $shortcode,
            ) use (
                $shortcodeTemplate,
                $format,
                $page,
            ): string {
                return $shortcodeTemplate->renderSimple($format, $page, ['shortcode' => $shortcode]);
            };
        }
        $environment = new CommonMarkEnvironment([
            'shortcodes' => ['shortcodes' => $shortcodes],
            'basildon' => ['heading_offset' => $headingOffset],
        ]);
        $environment->addExtension(new FootnoteExtension());
        $environment->addExtension(new ShortcodeExtension());
        $environment->addExtension(new AutolinkExtension());
        $environment->addExtension(new TableExtension());
        $environment->addExtension(new HeadingOffsetExtension());

        return $environment;
    }

    private function getCachePool(string $subdir): CacheItemPoolInterface
    {
        return new FilesystemAdapter($subdir, 0, $this->site->getDir() . '/cache/');
    }

    private function getJsonOrXml(string $format, ?string $url): mixed
    {
        if ($url === null) {
            return null;
        }
        $cacheKeyVersion = 2;
        $cacheKey = md5($url) . '_' . $cacheKeyVersion;
        if (isset(self::$data[$format][$cacheKey])) {
            return self::$data[$format][$cacheKey];
        }
        $cache = $this->getCachePool($format . '_' . parse_url($url, PHP_URL_HOST));
        $cacheItem = $cache->getItem($cacheKey);
        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }
        CommandBase::writeln("Get $format data: $url");
        $client = $this->site->getHttpClient();
        self::$data[$format][$cacheKey] = $client->get($url)->getBody()->getContents();
        $cacheItem->set(self::$data[$format][$cacheKey]);
        $cache->save($cacheItem);

        return self::$data[$format][$cacheKey];
    }
}
