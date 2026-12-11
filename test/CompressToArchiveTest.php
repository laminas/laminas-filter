<?php

declare(strict_types=1);

namespace LaminasTest\Filter;

use Laminas\Diactoros\UploadedFile;
use Laminas\Filter\Compress\ArchiveAdapterInterface;
use Laminas\Filter\Compress\TarAdapter;
use Laminas\Filter\Compress\ZipAdapter;
use Laminas\Filter\CompressToArchive;
use Laminas\Filter\Exception\RuntimeException;
use LaminasTest\Filter\Compress\TmpDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function assert;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function implode;
use function is_dir;
use function is_file;
use function is_string;
use function mkdir;
use function sprintf;
use function str_replace;
use function sys_get_temp_dir;
use function unlink;

use const UPLOAD_ERR_OK;

/** @psalm-import-type Options from CompressToArchive */
final class CompressToArchiveTest extends TestCase
{
    private const ARCHIVED_FILE_NAME = 'LaminasCompressToArchiveTestContent.txt';

    /** @var non-empty-string */
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/LaminasCompressToArchiveTest';
        if (! is_dir($this->tmp)) {
            mkdir($this->tmp);
        }
    }

    protected function tearDown(): void
    {
        TmpDirectory::cleanUp($this->tmp);

        // ZipAdapter::archiveStringToFile() writes the string to a temporary file before archiving it.
        $intermediateFile = sys_get_temp_dir() . '/' . self::ARCHIVED_FILE_NAME;
        if (is_file($intermediateFile)) {
            unlink($intermediateFile);
        }
    }

    /** @return array<string, array{0: Options}> */
    public static function optionsProvider(): array
    {
        $basePath = sys_get_temp_dir() . '/LaminasCompressToArchiveTest';
        if (! is_dir($basePath)) {
            mkdir($basePath);
        }

        return [
            'Zip as String' => [
                [
                    'adapter' => 'zip',
                    'archive' => $basePath . '/archive.zip',
                ],
            ],
            'Zip Instance'  => [
                [
                    'adapter' => new ZipAdapter(),
                    'archive' => $basePath . '/archive.zip',
                ],
            ],
            'Tar as String' => [
                [
                    'adapter' => 'tar',
                    'archive' => $basePath . '/archive.tar',
                ],
            ],
            'Tar Instance'  => [
                [
                    'adapter' => new TarAdapter(),
                    'archive' => $basePath . '/archive.tar',
                ],
            ],
        ];
    }

    /** @return array<string, array{0: Options}> */
    public static function stringArchiveOptionsProvider(): array
    {
        $basePath = sys_get_temp_dir() . '/LaminasCompressToArchiveTest';

        return [
            'Zip' => [
                [
                    'adapter'  => new ZipAdapter(),
                    'archive'  => $basePath . '/string-archive.zip',
                    'fileName' => self::ARCHIVED_FILE_NAME,
                ],
            ],
            'Tar' => [
                [
                    'adapter'  => new TarAdapter(),
                    'archive'  => $basePath . '/string-archive.tar',
                    'fileName' => self::ARCHIVED_FILE_NAME,
                ],
            ],
        ];
    }

    /** @param Options $options */
    #[DataProvider('optionsProvider')]
    public function testAFilePathWillBeCompressedToTheConfiguredArchive(array $options): void
    {
        $filter = new CompressToArchive($options);
        $path   = __DIR__ . '/Compress/fixtures/directory-to-compress/File1.txt';

        self::assertFileDoesNotExist($options['archive']);
        $result = $filter->__invoke($path);
        self::assertFileExists($options['archive']);
        self::assertSame($options['archive'], $result);
    }

    /** @param Options $options */
    #[DataProvider('optionsProvider')]
    public function testADirectoryWillBeCompressedToTheConfiguredArchive(array $options): void
    {
        $filter = new CompressToArchive($options);
        $path   = __DIR__ . '/Compress/fixtures/directory-to-compress';

        self::assertFileDoesNotExist($options['archive']);
        $result = $filter->__invoke($path);
        self::assertFileExists($options['archive']);
        self::assertSame($options['archive'], $result);
    }

    /** @param Options $options */
    #[DataProvider('optionsProvider')]
    public function testAPHPFileArrayWillYieldACompressedArchive(array $options): void
    {
        $filter = new CompressToArchive($options);
        $path   = __DIR__ . '/Compress/fixtures/directory-to-compress/File1.txt';
        $files  = [
            'error'    => UPLOAD_ERR_OK,
            'tmp_name' => $path,
            'name'     => 'Foo.txt',
            'type'     => 'text/plain',
            'size'     => 0,
        ];

        self::assertFileDoesNotExist($options['archive']);
        $result = $filter->__invoke($files);
        self::assertFileExists($options['archive']);
        self::assertSame($options['archive'], $result);
    }

    /** @param Options $options */
    #[DataProvider('optionsProvider')]
    public function testPsrUploadedFileCompression(array $options): void
    {
        $filter = new CompressToArchive($options);
        $path   = __DIR__ . '/Compress/fixtures/directory-to-compress/File1.txt';
        $size   = filesize($path);
        self::assertIsInt($size);
        $upload = new UploadedFile(
            $path,
            $size,
            UPLOAD_ERR_OK,
            'Foo.txt',
            'text/plain',
        );

        self::assertFileDoesNotExist($options['archive']);
        $result = $filter->__invoke($upload);
        self::assertFileExists($options['archive']);
        self::assertSame($options['archive'], $result);
    }

    public function testArbitraryStringsWillBeCompressedInAnArchivedFile(): void
    {
        $adapter = new ZipAdapter();
        $options = [
            'adapter'  => $adapter,
            'archive'  => $this->tmp . '/archive.zip',
            'fileName' => 'File.txt',
        ];
        $filter  = new CompressToArchive($options);
        $archive = $filter->filter('Some Text');
        self::assertFileExists($archive);

        $adapter->expandArchive($archive, $this->tmp);
        $expectFile = $this->tmp . '/File.txt';
        self::assertFileExists($expectFile);
        self::assertSame('Some Text', file_get_contents($expectFile));
    }

    /** @param Options $options */
    #[DataProvider('stringArchiveOptionsProvider')]
    public function testAPlainStringIsArchivedUnderTheConfiguredFileName(array $options): void
    {
        $content = 'my notes: hello';
        $filter  = new CompressToArchive($options);
        $result  = $filter->filter($content);
        self::assertSame($options['archive'], $result);

        $adapter = $options['adapter'] ?? null;
        self::assertInstanceOf(ArchiveAdapterInterface::class, $adapter);
        self::assertSame(
            [self::ARCHIVED_FILE_NAME => $content],
            $this->expandAndReadEntries($adapter, $options['archive']),
        );
    }

    /** @param Options $options */
    #[DataProvider('stringArchiveOptionsProvider')]
    public function testAStringNamingAnExistingFileIsNeverResolvedAsAPath(array $options): void
    {
        $secret = 'S3CRET-LOCAL-FILE-MARKER';
        $path   = $this->tmp . '/local-secret.php';
        file_put_contents($path, sprintf('<?php return ["password" => "%s"];', $secret));

        $filter = new CompressToArchive($options);
        $result = $filter->filter($path);
        self::assertSame($options['archive'], $result);

        $adapter = $options['adapter'] ?? null;
        self::assertInstanceOf(ArchiveAdapterInterface::class, $adapter);
        $entries = $this->expandAndReadEntries($adapter, $options['archive']);

        self::assertStringNotContainsString(
            $secret,
            implode("\n", $entries),
            'Contents of a local file must never leak into an archive of a literal string',
        );
        self::assertSame([self::ARCHIVED_FILE_NAME => $path], $entries);
    }

    /** @param Options $options */
    #[DataProvider('stringArchiveOptionsProvider')]
    public function testAStringNamingAnExistingDirectoryIsNeverResolvedAsAPath(array $options): void
    {
        $secret    = 'S3CRET-LOCAL-DIRECTORY-MARKER';
        $directory = $this->tmp . '/secret-directory';
        if (! is_dir($directory)) {
            mkdir($directory);
        }
        file_put_contents($directory . '/local-secret.php', sprintf('<?php return ["password" => "%s"];', $secret));

        $filter = new CompressToArchive($options);
        $result = $filter->filter($directory);
        self::assertSame($options['archive'], $result);

        $adapter = $options['adapter'] ?? null;
        self::assertInstanceOf(ArchiveAdapterInterface::class, $adapter);
        $entries = $this->expandAndReadEntries($adapter, $options['archive']);

        self::assertStringNotContainsString(
            $secret,
            implode("\n", $entries),
            'Contents of a local directory must never leak into an archive of a literal string',
        );
        self::assertSame([self::ARCHIVED_FILE_NAME => $directory], $entries);
    }

    /** @param Options $options */
    #[DataProvider('stringArchiveOptionsProvider')]
    public function testAPHPFileArrayIsStillArchivedAsAFileWhenFileNameIsConfigured(array $options): void
    {
        $filter = new CompressToArchive($options);
        $path   = __DIR__ . '/Compress/fixtures/directory-to-compress/File1.txt';
        $files  = [
            'error'    => UPLOAD_ERR_OK,
            'tmp_name' => $path,
            'name'     => 'Foo.txt',
            'type'     => 'text/plain',
            'size'     => 0,
        ];

        self::assertFileDoesNotExist($options['archive']);
        $result = $filter->__invoke($files);
        self::assertFileExists($options['archive']);
        self::assertSame($options['archive'], $result);

        $adapter  = $options['adapter'] ?? null;
        $contents = file_get_contents($path);
        self::assertInstanceOf(ArchiveAdapterInterface::class, $adapter);
        self::assertIsString($contents);
        self::assertSame(
            ['File1.txt' => $contents],
            $this->expandAndReadEntries($adapter, $options['archive']),
        );
    }

    /** @param Options $options */
    #[DataProvider('stringArchiveOptionsProvider')]
    public function testAPsrUploadedFileIsStillArchivedAsAFileWhenFileNameIsConfigured(array $options): void
    {
        $filter = new CompressToArchive($options);
        $path   = __DIR__ . '/Compress/fixtures/directory-to-compress/File1.txt';
        $size   = filesize($path);
        self::assertIsInt($size);
        $upload = new UploadedFile(
            $path,
            $size,
            UPLOAD_ERR_OK,
            'Foo.txt',
            'text/plain',
        );

        self::assertFileDoesNotExist($options['archive']);
        $result = $filter->__invoke($upload);
        self::assertFileExists($options['archive']);
        self::assertSame($options['archive'], $result);

        $adapter  = $options['adapter'] ?? null;
        $contents = file_get_contents($path);
        self::assertInstanceOf(ArchiveAdapterInterface::class, $adapter);
        self::assertIsString($contents);
        self::assertSame(
            ['File1.txt' => $contents],
            $this->expandAndReadEntries($adapter, $options['archive']),
        );
    }

    /** @param Options $options */
    #[DataProvider('stringArchiveOptionsProvider')]
    public function testAnEmptyStringIsArchivedAsAnEmptyFileUnderTheConfiguredFileName(array $options): void
    {
        $filter = new CompressToArchive($options);
        $result = $filter->filter('');
        self::assertSame($options['archive'], $result);

        $adapter = $options['adapter'] ?? null;
        self::assertInstanceOf(ArchiveAdapterInterface::class, $adapter);
        self::assertSame(
            [self::ARCHIVED_FILE_NAME => ''],
            $this->expandAndReadEntries($adapter, $options['archive']),
        );
    }

    /** @param Options $options */
    #[DataProvider('optionsProvider')]
    public function testAnEmptyStringCannotBeCompressedWithoutConfiguringTheFileNameOption(array $options): void
    {
        $filter = new CompressToArchive($options);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The `fileName` option must be present when compressing arbitrary strings');

        $filter->filter('');
    }

    /** @param Options $options */
    #[DataProvider('stringArchiveOptionsProvider')]
    public function testAnExplicitlyNullFileNameKeepsFilePathResolution(array $options): void
    {
        $options['fileName'] = null;
        $filter              = new CompressToArchive($options);
        $path                = __DIR__ . '/Compress/fixtures/directory-to-compress/File1.txt';

        self::assertFileDoesNotExist($options['archive']);
        $result = $filter->__invoke($path);
        self::assertFileExists($options['archive']);
        self::assertSame($options['archive'], $result);

        $adapter  = $options['adapter'] ?? null;
        $contents = file_get_contents($path);
        self::assertInstanceOf(ArchiveAdapterInterface::class, $adapter);
        self::assertIsString($contents);
        self::assertSame(
            ['File1.txt' => $contents],
            $this->expandAndReadEntries($adapter, $options['archive']),
        );
    }

    /** @param Options $options */
    #[DataProvider('optionsProvider')]
    public function testYouCannotCompressArbitraryStringsWithoutConfiguringTheFileNameOption(array $options): void
    {
        $filter = new CompressToArchive($options);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The `fileName` option must be present when compressing arbitrary strings');

        $filter->filter('Whatever');
    }

    /** @return list<array{0: mixed}> */
    public static function unfilteredProvider(): array
    {
        return [
            [null],
            [123],
            [['foo']],
            [(object) ['foo' => 'bar']],
            [1.5],
            [true],
        ];
    }

    #[DataProvider('unfilteredProvider')]
    public function testUnfilteredArguments(mixed $value): void
    {
        $filter = new CompressToArchive([
            'archive' => $this->tmp . '/archive.tar',
        ]);

        self::assertSame($value, $filter->filter($value));
    }

    #[DataProvider('unfilteredProvider')]
    public function testUnfilteredArgumentsAreNotAffectedByTheFileNameOption(mixed $value): void
    {
        $archive = $this->tmp . '/unfiltered.zip';
        $filter  = new CompressToArchive([
            'adapter'  => new ZipAdapter(),
            'archive'  => $archive,
            'fileName' => self::ARCHIVED_FILE_NAME,
        ]);

        self::assertSame($value, $filter->filter($value));
        self::assertFileDoesNotExist($archive);
    }

    /**
     * @param non-empty-string $archive
     * @return array<string, string>
     */
    private function expandAndReadEntries(ArchiveAdapterInterface $adapter, string $archive): array
    {
        $target = $this->tmp . '/expanded';
        if (! is_dir($target)) {
            mkdir($target);
        }

        $adapter->expandArchive($archive, $target);

        $entries  = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($target, RecursiveDirectoryIterator::KEY_AS_PATHNAME),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $key => $item) {
            assert(is_string($key));
            assert($item instanceof SplFileInfo);

            if (! $item->isFile()) {
                continue;
            }

            $contents = file_get_contents($key);
            assert(is_string($contents));
            $entries[str_replace($target . '/', '', $key)] = $contents;
        }

        return $entries;
    }
}
