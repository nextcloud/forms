<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Forms\Tests\Unit\Service;

use OCA\Forms\Service\HeaderImageService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class HeaderImageServiceTest extends TestCase {
	private IAppData|MockObject $appData;
	private IAppConfig|MockObject $appConfig;
	private IDBConnection|MockObject $db;
	private HeaderImageService $headerImageService;
	/** @var array<string, string> */
	private array $uploaded = [];
	/** @var array<string, string> */
	private array $previews = [];
	/** @var array<string, mixed> */
	private array $config = [];
	/** @var array<string, string> */
	private array $cached = [];
	private ?string $tempFile = null;

	public function setUp(): void {
		parent::setUp();

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$this->appData = $this->createMock(IAppData::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getAppValueArray')->willReturnCallback(fn (string $key, array $default): array => $this->config[$key] ?? $default);
		$this->appConfig->method('getAppValueBool')->willReturnCallback(fn (string $key, bool $default): bool => $this->config[$key] ?? $default);
		$this->appConfig->method('setAppValueArray')->willReturnCallback(function (string $key, array $value): bool {
			$this->config[$key] = $value;
			return true;
		});
		$this->db = $this->createMock(IDBConnection::class);
		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key): ?string => $this->cached[$key] ?? null);
		$cache->method('set')->willReturnCallback(function (string $key, string $value): bool {
			$this->cached[$key] = $value;
			return true;
		});
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);
		$this->headerImageService = new HeaderImageService($l10n, $this->appData, $this->appConfig, $this->db, $cacheFactory);
	}

	public function tearDown(): void {
		if ($this->tempFile !== null) {
			unlink($this->tempFile);
		}
		parent::tearDown();
	}

	/**
	 * @param array<string, string> $files content of the uploaded images by file name
	 * @param array<string, string> $previews content of their copies for the picker by file name
	 */
	private function mockUploaded(array $files, array $previews = []): void {
		$this->uploaded = $files;
		$this->previews = $previews;
		$folders = ['headers' => $this->mockFolder('uploaded'), 'header-previews' => $this->mockFolder('previews')];
		$this->appData->method('getFolder')->willReturnCallback(fn (string $name): ISimpleFolder => $folders[$name]);
	}

	/**
	 * @param 'uploaded'|'previews' $files the property holding the files of the folder
	 */
	private function mockFolder(string $files): ISimpleFolder {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('getDirectoryListing')->willReturnCallback(fn (): array => array_map(
			fn (string $name): ISimpleFile => $this->mockFile($files, $name), array_keys($this->$files),
		));
		$folder->method('getFile')->willReturnCallback(function (string $name) use ($files): ISimpleFile {
			if (!array_key_exists($name, $this->$files)) {
				throw new NotFoundException();
			}
			return $this->mockFile($files, $name);
		});
		$folder->method('newFile')->willReturnCallback(function (string $name, string $content) use ($files): ISimpleFile {
			$this->$files[$name] = $content;
			return $this->mockFile($files, $name);
		});
		return $folder;
	}

	/**
	 * @param 'uploaded'|'previews' $files the property holding the files of the folder
	 */
	private function mockFile(string $files, string $name): ISimpleFile {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getName')->willReturn($name);
		$file->method('getContent')->willReturnCallback(fn (): string => $this->$files[$name]);
		$file->method('getMimeType')->willReturn('image/png');
		$file->method('putContent')->willReturnCallback(function (string $content) use ($files, $name): void {
			$this->$files[$name] = $content;
		});
		$file->method('delete')->willReturnCallback(function () use ($files, $name): void {
			unset($this->$files[$name]);
		});
		return $file;
	}

	private function writeTempFile(string $content): string {
		$this->tempFile = tempnam(sys_get_temp_dir(), 'forms-header');
		file_put_contents($this->tempFile, $content);
		return $this->tempFile;
	}

	private static function png(int $width, int $height): string {
		$image = imagecreatetruecolor($width, $height);
		imagefill($image, 0, 0, imagecolorallocate($image, 0, 130, 201));
		ob_start();
		imagepng($image);
		return ob_get_clean();
	}

	public function testEveryShippedFileIsListedOnce(): void {
		$this->appData->method('getFolder')->willThrowException(new NotFoundException());
		$names = array_column($this->headerImageService->getImages(), 'name');
		$files = array_map('basename', glob(__DIR__ . '/../../../img/headers/*.webp'));

		sort($names);
		$this->assertSame($files, $names);
		$this->assertGreaterThanOrEqual(20, count($names));
	}

	public function testShippedImagesCarryTitleAndDescription(): void {
		$this->appData->method('getFolder')->willThrowException(new NotFoundException());
		foreach ($this->headerImageService->getImages() as $image) {
			$this->assertNotSame('', $image['title'], $image['name']);
			$this->assertNotSame('', $image['alt'], $image['name']);
			$this->assertTrue($image['shipped']);
		}
	}

	public function testEveryShippedImageHasAPreview(): void {
		$this->appData->method('getFolder')->willThrowException(new NotFoundException());
		foreach ($this->headerImageService->getImages() as $image) {
			$size = getimagesize(__DIR__ . '/../../../img/headers/preview/' . $image['name']);
			$this->assertSame([800, 200], [$size[0], $size[1]], $image['name']);
		}
	}

	public function testShippedImagesStayWithinTheirSizeBudget(): void {
		$size = array_sum(array_map('filesize', glob(__DIR__ . '/../../../img/headers/{,preview/}*.webp', GLOB_BRACE)));

		$this->assertLessThanOrEqual(8 * 1024 * 1024, $size);
	}

	public function testHiddenShippedImagesAreOnlyListedOnRequest(): void {
		$this->mockUploaded([]);
		$this->config['hiddenHeaderImages'] = ['nextcloud-party.webp'];

		$this->assertNotContains('nextcloud-party.webp', array_column($this->headerImageService->getImages(), 'name'));
		$this->assertContains('nextcloud-party.webp', array_column($this->headerImageService->getImages(true), 'name'));
		$this->assertTrue($this->headerImageService->exists('nextcloud-party.webp'));
		$this->assertFalse($this->headerImageService->isAvailable('nextcloud-party.webp'));
		$this->assertTrue($this->headerImageService->isAvailable('nextcloud-wedding.webp'));
	}

	public function testShippedImagesTurnedOffAreOnlyListedOnRequest(): void {
		$this->mockUploaded(['team.png' => 'b']);
		$this->config['allowShippedHeaderImages'] = false;

		$this->assertSame(['team.png'], array_column($this->headerImageService->getImages(), 'name'));
		$this->assertContains('nextcloud-party.webp', array_column($this->headerImageService->getImages(true), 'name'));
		$this->assertTrue($this->headerImageService->exists('nextcloud-party.webp'));
		$this->assertFalse($this->headerImageService->isAvailable('nextcloud-party.webp'));
		$this->assertTrue($this->headerImageService->isAvailable('team.png'));
	}

	public function testHiddenUploadedImagesAreOnlyListedOnRequest(): void {
		$this->mockUploaded(['team.png' => 'b', 'board.png' => 'a']);
		$this->config['hiddenHeaderImages'] = ['team.png'];

		$this->assertSame(['board.png'], array_column(array_slice($this->headerImageService->getImages(), 0, 1), 'name'));
		$this->assertSame(['board.png', 'team.png'], array_column(array_slice($this->headerImageService->getImages(true), 0, 2), 'name'));
		$this->assertFalse($this->headerImageService->isAvailable('team.png'));
		$this->assertTrue($this->headerImageService->isAvailable('board.png'));
	}

	public function testUploadedImagesLeadTheShippedOnesByName(): void {
		$this->mockUploaded(['team.png' => 'b', 'Board.jpg' => 'a']);

		$images = $this->headerImageService->getImages();

		$this->assertSame([
			['name' => 'Board.jpg', 'title' => 'Board', 'alt' => '', 'shipped' => false],
			['name' => 'team.png', 'title' => 'team', 'alt' => '', 'shipped' => false],
		], array_slice($images, 0, 2));
		$this->assertSame([true], array_values(array_unique(array_column(array_slice($images, 2), 'shipped'))));
	}

	public function testGetImage(): void {
		$this->mockUploaded(['team.png' => 'png']);
		$image = $this->headerImageService->getImage('nextcloud-party.webp');

		$this->assertSame('image/webp', $image['mimeType']);
		$this->assertSame(file_get_contents(__DIR__ . '/../../../img/headers/nextcloud-party.webp'), $image['content']);
		$this->assertSame(md5($image['content']), $image['etag']);
		$this->assertSame(['content' => 'png', 'mimeType' => 'image/png', 'etag' => md5('png')], $this->headerImageService->getImage('team.png'));
	}

	public function testGetPreview(): void {
		$this->mockUploaded(['team.png' => 'png', 'small.png' => 'tiny'], ['team.png' => 'copy']);

		$this->assertSame(file_get_contents(__DIR__ . '/../../../img/headers/preview/nextcloud-party.webp'), $this->headerImageService->getImage('nextcloud-party.webp', true)['content']);
		$this->assertSame(['content' => 'copy', 'mimeType' => 'image/png', 'etag' => md5('copy')], $this->headerImageService->getImage('team.png', true));
		$this->assertSame('tiny', $this->headerImageService->getImage('small.png', true)['content']);
	}

	public function testGetThumbnailOfAShippedImageIsASquare(): void {
		$thumbnail = $this->headerImageService->getThumbnail('nextcloud-party.webp');

		$this->assertSame('image/webp', $thumbnail['mimeType']);
		$this->assertSame(md5($thumbnail['content']), $thumbnail['etag']);
		$this->assertSame([200, 200], array_slice(getimagesizefromstring($thumbnail['content']), 0, 2));
	}

	public static function dataThumbnailSize(): array {
		return [
			'wide' => [800, 400, 256],
			'tall' => [100, 300, 100],
		];
	}

	/**
	 * @dataProvider dataThumbnailSize
	 */
	public function testGetThumbnailShowsTheCentreOfAnUploadedImage(int $width, int $height, int $size): void {
		$image = imagecreatetruecolor($width, $height);
		imagefilledrectangle($image, intdiv($width, 2) - 20, intdiv($height, 2) - 20, intdiv($width, 2) + 20, intdiv($height, 2) + 20, 0xff0000);
		ob_start();
		imagepng($image);
		$this->mockUploaded(['team.png' => ob_get_clean()]);

		$thumbnail = imagecreatefromstring($this->headerImageService->getThumbnail('team.png')['content']);

		$this->assertSame([$size, $size], [imagesx($thumbnail), imagesy($thumbnail)]);
		$this->assertSame(0xff0000, imagecolorat($thumbnail, intdiv($size, 2), intdiv($size, 2)) & 0xffffff);
		$this->assertSame(0, imagecolorat($thumbnail, 0, 0) & 0xffffff);
	}

	public function testGetThumbnailIsCutOnceUntilTheImageIsReplaced(): void {
		$png = function (int $size): string {
			ob_start();
			imagepng(imagecreatetruecolor($size, $size));
			return ob_get_clean();
		};
		$this->mockUploaded(['team.png' => $png(20)]);

		$thumbnail = $this->headerImageService->getThumbnail('team.png');
		$this->assertSame([base64_encode($thumbnail['content'])], array_values($this->cached));
		$this->cached = array_map(fn (): string => base64_encode('cached'), $this->cached);
		$this->assertSame('cached', $this->headerImageService->getThumbnail('team.png')['content']);

		$this->uploaded['team.png'] = $png(10);
		$this->assertSame(10, getimagesizefromstring($this->headerImageService->getThumbnail('team.png')['content'])[0]);
	}

	public function testGetThumbnailOfAnUnreadableOrUnknownImage(): void {
		$this->mockUploaded(['broken.png' => 'png']);

		$this->assertSame('png', $this->headerImageService->getThumbnail('broken.png')['content']);
		$this->assertSame([], $this->cached);
		$this->assertNull($this->headerImageService->getThumbnail('unknown.png'));
	}

	public static function dataUnknownImage(): array {
		return [
			'too long' => [str_repeat('a', 5000)],
			'unknown name' => ['board.webp'],
			'path' => ['../../appinfo/info.xml'],
			'hidden file' => ['.htaccess'],
			'empty' => [''],
		];
	}

	/**
	 * @dataProvider dataUnknownImage
	 */
	public function testUnknownImage(string $name): void {
		$this->mockUploaded(['team.png' => 'png']);

		$this->assertFalse($this->headerImageService->exists($name));
		$this->assertNull($this->headerImageService->getImage($name));
		$this->assertNull($this->headerImageService->getImage($name, true));
		$this->assertFalse($this->headerImageService->deleteImage($name));
		$this->assertNull($this->headerImageService->updateImage($name, 'Board', ''));
	}

	public function testAddImageEncodesAWidePngAgainAtTheMaximumWidth(): void {
		$this->mockUploaded([]);

		$image = $this->headerImageService->addImage('team.png', $this->writeTempFile(self::png(5000, 100)));

		$this->assertSame(['name' => 'team.png', 'title' => 'team', 'alt' => '', 'shipped' => false], $image);
		$stored = imagecreatefromstring($this->uploaded['team.png']);
		$this->assertSame(4096, imagesx($stored));
		$this->assertSame('image/png', (new \finfo(FILEINFO_MIME_TYPE))->buffer($this->uploaded['team.png']));
		$preview = imagecreatefromstring($this->previews['team.png']);
		$this->assertSame(800, imagesx($preview));
		$this->assertSame('image/png', (new \finfo(FILEINFO_MIME_TYPE))->buffer($this->previews['team.png']));
		$this->assertSame(['team.png' => substr(md5($this->uploaded['team.png']), 0, 8)], $this->headerImageService->getVersions());
	}

	public function testAddImageMakesNoPreviewOfANarrowImage(): void {
		$this->mockUploaded([]);

		$this->headerImageService->addImage('team.png', $this->writeTempFile(self::png(800, 200)));

		$this->assertArrayHasKey('team.png', $this->uploaded);
		$this->assertSame([], $this->previews);
	}

	public function testAddImageEncodesAJpegAgainWithoutItsMetadata(): void {
		$this->mockUploaded([]);
		$image = imagecreatetruecolor(40, 10);
		ob_start();
		imagejpeg($image);
		$jpeg = ob_get_clean();
		$comment = 'GPS 48.137154 11.576124';
		$withComment = substr($jpeg, 0, 2) . "\xFF\xFE" . pack('n', strlen($comment) + 2) . $comment . substr($jpeg, 2);

		$this->headerImageService->addImage('board.jpeg', $this->writeTempFile($withComment));

		$this->assertStringNotContainsString($comment, $this->uploaded['board.jpeg']);
		$this->assertSame('image/jpeg', (new \finfo(FILEINFO_MIME_TYPE))->buffer($this->uploaded['board.jpeg']));
	}

	public function testAddImageTurnsAJpegAsItsOrientationSays(): void {
		if (!function_exists('exif_read_data')) {
			$this->markTestSkipped('The exif extension is not installed');
		}
		$this->mockUploaded([]);
		$image = imagecreatetruecolor(40, 10);
		ob_start();
		imagejpeg($image);
		$jpeg = ob_get_clean();
		$tiff = "MM\x00\x2A" . pack('N', 8) . pack('n', 1) . pack('nnN', 0x0112, 3, 1) . pack('nn', 6, 0) . pack('N', 0);
		$exif = "Exif\x00\x00" . $tiff;
		$rotated = substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);

		$this->headerImageService->addImage('portrait.jpg', $this->writeTempFile($rotated));

		$stored = imagecreatefromstring($this->uploaded['portrait.jpg']);
		$this->assertSame(10, imagesx($stored));
		$this->assertSame(40, imagesy($stored));
	}

	public static function dataAddImageMirrorsAJpegAsItsOrientationSays(): array {
		return [
			'mirrored' => [2, 160, 40, [120, 10], [40, 10]],
			'upside down mirrored' => [4, 160, 40, [40, 30], [40, 10]],
			'transposed' => [5, 40, 160, [10, 40], [30, 120]],
			'transversed' => [7, 40, 160, [30, 120], [10, 40]],
		];
	}

	/**
	 * @dataProvider dataAddImageMirrorsAJpegAsItsOrientationSays
	 * @param array{int, int} $red a point in the red top left quarter of the image as taken
	 * @param array{int, int} $blue a point in the blue rest of the image as taken
	 */
	public function testAddImageMirrorsAJpegAsItsOrientationSays(int $orientation, int $width, int $height, array $red, array $blue): void {
		if (!function_exists('exif_read_data')) {
			$this->markTestSkipped('The exif extension is not installed');
		}
		$this->mockUploaded([]);
		$image = imagecreatetruecolor(160, 40);
		imagefill($image, 0, 0, imagecolorallocate($image, 0, 0, 255));
		imagefilledrectangle($image, 0, 0, 79, 19, imagecolorallocate($image, 255, 0, 0));
		ob_start();
		imagejpeg($image);
		$jpeg = ob_get_clean();
		$tiff = "MM\x00\x2A" . pack('N', 8) . pack('n', 1) . pack('nnN', 0x0112, 3, 1) . pack('nn', $orientation, 0) . pack('N', 0);
		$exif = "Exif\x00\x00" . $tiff;
		$mirrored = substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);

		$this->headerImageService->addImage('photo.jpg', $this->writeTempFile($mirrored));

		$stored = imagecreatefromstring($this->uploaded['photo.jpg']);
		$this->assertSame([$width, $height], [imagesx($stored), imagesy($stored)]);
		$this->assertGreaterThan(200, (imagecolorat($stored, ...$red) >> 16) & 0xFF);
		$this->assertGreaterThan(200, imagecolorat($stored, ...$blue) & 0xFF);
	}

	public function testAddImageStoresAGifAsUploaded(): void {
		$this->mockUploaded([]);
		$image = imagecreatetruecolor(5000, 10);
		ob_start();
		imagegif($image);
		$gif = ob_get_clean();

		$this->headerImageService->addImage('wave.gif', $this->writeTempFile($gif));

		$this->assertSame($gif, $this->uploaded['wave.gif']);
		$this->assertSame(800, imagesx(imagecreatefromstring($this->previews['wave.gif'])));
	}

	public function testAddImageStoresAWebpAsUploadedWithAWebpCopy(): void {
		if (!function_exists('imagewebp')) {
			$this->markTestSkipped('GD cannot encode WebP');
		}
		$this->mockUploaded([]);
		$image = imagecreatetruecolor(5000, 10);
		ob_start();
		imagewebp($image);
		$webp = ob_get_clean();

		$this->headerImageService->addImage('wave.webp', $this->writeTempFile($webp));

		$this->assertSame($webp, $this->uploaded['wave.webp']);
		$this->assertSame('image/webp', (new \finfo(FILEINFO_MIME_TYPE))->buffer($this->previews['wave.webp']));
		$this->assertSame(800, imagesx(imagecreatefromstring($this->previews['wave.webp'])));
	}

	public static function dataPaletteImage(): array {
		return [
			'PNG' => ['logo.png', 'imagepng'],
			'GIF' => ['logo.gif', 'imagegif'],
		];
	}

	/**
	 * @dataProvider dataPaletteImage
	 */
	public function testThePreviewOfAPaletteImageKeepsItsTransparency(string $name, callable $encode): void {
		$this->mockUploaded([]);
		$image = imagecreate(1600, 200);
		imagecolortransparent($image, imagecolorallocate($image, 255, 255, 255));
		imagefilledrectangle($image, 600, 50, 1000, 150, imagecolorallocate($image, 0, 130, 201));
		ob_start();
		$encode($image);

		$this->headerImageService->addImage($name, $this->writeTempFile(ob_get_clean()));

		$preview = $this->headerImageService->getImage($name, true);
		$this->assertSame('image/png', $preview['mimeType']);
		$copy = imagecreatefromstring($preview['content']);
		$this->assertSame([800, 100], [imagesx($copy), imagesy($copy)]);
		$this->assertSame(127, imagecolorsforindex($copy, imagecolorat($copy, 0, 0))['alpha']);
		$this->assertSame(['red' => 0, 'green' => 130, 'blue' => 201, 'alpha' => 0], imagecolorsforindex($copy, imagecolorat($copy, 400, 50)));
	}

	/**
	 * @dataProvider dataPaletteImage
	 */
	public function testTheThumbnailOfAPaletteImageKeepsItsTransparency(string $name, callable $encode): void {
		$image = imagecreate(200, 100);
		imagecolortransparent($image, imagecolorallocate($image, 255, 255, 255));
		imagefilledrectangle($image, 80, 30, 120, 70, imagecolorallocate($image, 0, 130, 201));
		ob_start();
		$encode($image);
		$this->mockUploaded([$name => ob_get_clean()]);

		$thumbnail = $this->headerImageService->getThumbnail($name);
		$this->assertSame('image/png', $thumbnail['mimeType']);
		$this->assertSame('image/png', (new \finfo(FILEINFO_MIME_TYPE))->buffer($thumbnail['content']));
		$thumbnail = imagecreatefromstring($thumbnail['content']);

		$this->assertSame(127, imagecolorsforindex($thumbnail, imagecolorat($thumbnail, 0, 0))['alpha']);
		$this->assertSame(['red' => 0, 'green' => 130, 'blue' => 201, 'alpha' => 0], imagecolorsforindex($thumbnail, imagecolorat($thumbnail, 50, 50)));
	}

	public static function dataAddImageRejects(): array {
		return [
			'svg' => ['logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>', 'Upload a JPEG, PNG, GIF or WebP image whose file name ends in the extension of its type.'],
			'text' => ['notes.png', 'Not an image', 'Upload a JPEG, PNG, GIF or WebP image whose file name ends in the extension of its type.'],
			'png named as jpeg' => ['team.jpg', self::png(10, 10), 'Upload a JPEG, PNG, GIF or WebP image whose file name ends in the extension of its type.'],
			'png without extension' => ['team', self::png(10, 10), 'Upload a JPEG, PNG, GIF or WebP image whose file name ends in the extension of its type.'],
			'path' => ['../team.png', self::png(10, 10), 'The file name cannot be used.'],
			'hidden file' => ['.team.png', self::png(10, 10), 'The file name cannot be used.'],
			'too long' => [str_repeat('a', 197) . '.png', self::png(10, 10), 'The file name cannot be used.'],
			'shipped name' => ['nextcloud-party.webp', '', 'Upload a JPEG, PNG, GIF or WebP image whose file name ends in the extension of its type.'],
			'uploaded name' => ['board.png', self::png(10, 10), 'An image named "board.png" is already in the library.'],
			'too many pixels' => ['huge.png', "\x89PNG\r\n\x1A\n" . pack('N', 13) . 'IHDR' . pack('NN', 6000, 5000) . "\x08\x02\x00\x00\x00" . pack('N', 0), 'The image is too large. Use an image of at most 25 megapixels.'],
			'unreadable png' => ['broken.png', "\x89PNG\r\n\x1A\n" . pack('N', 13) . 'IHDR' . pack('NN', 10, 10) . "\x08\x02\x00\x00\x00" . pack('N', 0), 'The image could not be read.'],
		];
	}

	/**
	 * @dataProvider dataAddImageRejects
	 */
	public function testAddImageRejects(string $name, string $content, string $message): void {
		$this->mockUploaded(['board.png' => 'png']);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage($message);
		$this->headerImageService->addImage($name, $this->writeTempFile($content));
	}

	public function testAddImageRejectsTheNameOfAShippedImage(): void {
		$this->mockUploaded([]);

		$this->expectExceptionMessage('An image named "nextcloud-party.webp" is already in the library.');
		$this->headerImageService->addImage('nextcloud-party.webp', __DIR__ . '/../../../img/headers/nextcloud-party.webp');
	}

	public function testReplaceImageKeepsNameTextsAndHiddenState(): void {
		$this->mockUploaded(['team.png' => 'old'], ['team.png' => 'old copy']);
		$this->config['header_image_texts'] = ['team.png' => ['title' => 'Team', 'alt' => 'Our team']];
		$this->config['hiddenHeaderImages'] = ['team.png'];
		$this->config['header_image_versions'] = ['team.png' => 'old'];

		$image = $this->headerImageService->replaceImage('team.png', $this->writeTempFile(self::png(1600, 400)));

		$this->assertSame(['name' => 'team.png', 'title' => 'Team', 'alt' => 'Our team', 'shipped' => false], $image);
		$this->assertSame(1600, imagesx(imagecreatefromstring($this->uploaded['team.png'])));
		$this->assertSame(800, imagesx(imagecreatefromstring($this->previews['team.png'])));
		$this->assertSame(['team.png'], $this->config['hiddenHeaderImages']);
		$this->assertSame(['team.png' => substr(md5($this->uploaded['team.png']), 0, 8)], $this->headerImageService->getVersions(true));
	}

	public function testReplaceImageWithANarrowImageDropsTheCopy(): void {
		$this->mockUploaded(['team.png' => 'old'], ['team.png' => 'old copy']);

		$this->headerImageService->replaceImage('team.png', $this->writeTempFile(self::png(800, 200)));

		$this->assertSame(800, imagesx(imagecreatefromstring($this->uploaded['team.png'])));
		$this->assertSame([], $this->previews);
	}

	public function testReplaceImageRejectsAnotherType(): void {
		$this->mockUploaded(['team.jpg' => 'old']);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Upload an image of the type of "team.jpg", with the same file extension.');
		$this->headerImageService->replaceImage('team.jpg', $this->writeTempFile(self::png(800, 200)));
	}

	public function testReplaceImageLeavesShippedAndUnknownImagesAlone(): void {
		$this->mockUploaded([]);

		$this->assertNull($this->headerImageService->replaceImage('nextcloud-party.webp', $this->writeTempFile(self::png(800, 200))));
		$this->assertNull($this->headerImageService->replaceImage('team.png', $this->tempFile));
		$this->assertSame([], $this->uploaded);
	}

	public function testDeleteImage(): void {
		$this->mockUploaded(['team.png' => 'png', 'board.png' => 'png'], ['team.png' => 'copy']);
		$this->config['header_image_texts'] = ['team.png' => ['title' => 'Team', 'alt' => 'Our team'], 'board.png' => ['title' => 'Board', 'alt' => '']];
		$this->config['hiddenHeaderImages'] = ['nextcloud-party.webp', 'team.png'];
		$this->config['header_image_versions'] = ['team.png' => 'a1', 'board.png' => 'b2'];
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('like')->with('header_image_json', '%"library":"team.png"%')->willReturn('shows team.png');
		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnArgument(0);
		$qb->expects($this->once())->method('update')->with('forms_v2_forms')->willReturnSelf();
		$qb->expects($this->once())->method('set')->with('header_image_json', null)->willReturnSelf();
		$qb->expects($this->once())->method('where')->with('shows team.png')->willReturnSelf();
		$qb->expects($this->once())->method('executeStatement');
		$this->db->method('getQueryBuilder')->willReturn($qb);
		$this->db->method('escapeLikeParameter')->willReturnArgument(0);

		$this->assertTrue($this->headerImageService->deleteImage('team.png'));
		$this->assertFalse($this->headerImageService->exists('team.png'));
		$this->assertSame([], $this->previews);
		$this->assertSame(['board.png' => ['title' => 'Board', 'alt' => '']], $this->config['header_image_texts']);
		$this->assertSame(['nextcloud-party.webp'], $this->config['hiddenHeaderImages']);
		$this->assertSame(['board.png' => 'b2'], $this->headerImageService->getVersions());
		$this->assertFalse($this->headerImageService->deleteImage('nextcloud-party.webp'));
	}

	public function testVersionsOfHiddenImagesAreOnlyGivenOnRequest(): void {
		$this->config['header_image_versions'] = ['team.png' => 'a1', 'board.png' => 'b2', 'broken' => 3];
		$this->config['hiddenHeaderImages'] = ['team.png'];

		$this->assertSame(['board.png' => 'b2'], $this->headerImageService->getVersions());
		$this->assertSame(['team.png' => 'a1', 'board.png' => 'b2'], $this->headerImageService->getVersions(true));
	}

	public function testUpdateImageSetsTitleAndDescription(): void {
		$this->mockUploaded(['team.png' => 'png', 'board.png' => 'png']);

		$image = $this->headerImageService->updateImage('team.png', 'Our team', 'Five people in front of a blue wall');

		$this->assertSame(['name' => 'team.png', 'title' => 'Our team', 'alt' => 'Five people in front of a blue wall', 'shipped' => false], $image);
		$this->assertSame([
			['name' => 'board.png', 'title' => 'board', 'alt' => '', 'shipped' => false],
			['name' => 'team.png', 'title' => 'Our team', 'alt' => 'Five people in front of a blue wall', 'shipped' => false],
		], array_slice($this->headerImageService->getImages(), 0, 2));
		$this->assertSame('team', $this->headerImageService->updateImage('team.png', '', '')['title']);
	}

	public function testUpdateImageLeavesShippedImagesAlone(): void {
		$this->mockUploaded([]);

		$this->assertNull($this->headerImageService->updateImage('nextcloud-party.webp', 'Party', ''));
		$this->assertArrayNotHasKey('header_image_texts', $this->config);
	}

	public static function dataUpdateImageRejects(): array {
		return [
			'title' => [str_repeat('a', 201), ''],
			'description' => ['', str_repeat('a', 1025)],
		];
	}

	/**
	 * @dataProvider dataUpdateImageRejects
	 */
	public function testUpdateImageRejectsTooLongTexts(string $title, string $alt): void {
		$this->mockUploaded(['team.png' => 'png']);

		$this->expectExceptionMessage('The title or the description is too long.');
		$this->headerImageService->updateImage('team.png', $title, $alt);
	}
}
