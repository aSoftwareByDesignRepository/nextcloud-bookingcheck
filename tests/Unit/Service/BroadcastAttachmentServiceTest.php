<?php

declare(strict_types=1);

namespace OCA\BookingCheck\Tests\Unit\Service;

use OCA\BookingCheck\Exception\ValidationException;
use OCA\BookingCheck\Service\AvScanService;
use OCA\BookingCheck\Service\BroadcastAttachmentService;
use OCA\BookingCheck\Service\UploadGateService;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * FM-03 validation surface: the broadcast attachment narrows the shared
 * upload gate to PDF/JPG/PNG ≤ 5 MB, fails closed on AV, and remaps
 * gate errors onto the `attachment` wire field.
 */
final class BroadcastAttachmentServiceTest extends TestCase
{
	private BroadcastAttachmentService $svc;
	private AvScanService $av;
	private ISimpleFolder $dir;
	/** @var list<string> */
	private array $tmpFiles = [];
	/** @var list<array{0:string,1:string}> */
	private array $written = [];

	protected function setUp(): void
	{
		$this->dir = $this->createMock(ISimpleFolder::class);
		$this->dir->method('newFile')->willReturnCallback(function (string $n, $c) {
			$this->written[] = [$n, (string)$c];
			return $this->createMock(\OCP\Files\SimpleFS\ISimpleFile::class);
		});
		$factory = $this->createMock(IAppData::class);
		$factory->method('getFolder')->with('broadcast-attachments')->willReturn($this->dir);
		$this->av = $this->createMock(AvScanService::class);
		$this->av->method('scan')->willReturn('none'); // AV off → fail-open allowed
		$this->svc = new BroadcastAttachmentService(
			$this->createMock(IDBConnection::class), $factory,
			new UploadGateService(), $this->av);
	}

	protected function tearDown(): void
	{
		foreach ($this->tmpFiles as $f) {
			@unlink($f);
		}
	}

	private function upload(string $name, string $body): array
	{
		$tmp = tempnam(sys_get_temp_dir(), 'bckatt-');
		file_put_contents($tmp, $body);
		$this->tmpFiles[] = $tmp;
		return ['name' => $name, 'tmp_name' => $tmp, 'size' => strlen($body),
			'type' => 'application/octet-stream', 'error' => UPLOAD_ERR_OK];
	}

	private function fieldError(array $file): array
	{
		try {
			$this->svc->store($file);
		} catch (ValidationException $e) {
			return $e->getFields();
		}
		return [];
	}

	public function testHonestPdfStores(): void
	{
		$r = $this->svc->store($this->upload('briefing.pdf', "%PDF-1.4 content"));
		self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $r['ref']);
		self::assertSame('briefing.pdf', $r['name']);
		self::assertSame('application/pdf', $r['mime']);
		self::assertSame(hash('sha256', "%PDF-1.4 content"), $r['sha256']);
		// stored under the random ref, never the user filename
		self::assertCount(1, $this->written);
		self::assertSame($r['ref'], $this->written[0][0]);
	}

	public function testJpgAndPngAllowed(): void
	{
		$jpg = $this->svc->store($this->upload('p.jpg', "\xFF\xD8\xFF\xE0" . str_repeat('x', 16)));
		self::assertSame('image/jpeg', $jpg['mime']);
		$png = $this->svc->store($this->upload('p.png', "\x89\x50\x4E\x47\x0D\x0A\x1A\x0A" . str_repeat('x', 16)));
		self::assertSame('image/png', $png['mime']);
	}

	public function testOversizeRejectedBeforeGate(): void
	{
		$f = $this->upload('big.pdf', 'x');
		$f['size'] = 5 * 1024 * 1024 + 1; // header lies — still refused on declared size
		$fields = $this->fieldError($f);
		self::assertArrayHasKey('attachment', $fields);
		self::assertStringContainsString('5 MB', $fields['attachment']);
		self::assertSame([], $this->written); // nothing touched storage
	}

	public function testZeroSizeRejected(): void
	{
		$fields = $this->fieldError($this->upload('empty.pdf', ''));
		self::assertArrayHasKey('attachment', $fields);
	}

	public function testGateAllowedTypeOutsidePolicyRejected(): void
	{
		// txt passes the shared gate (no magic requirement) but is not
		// a broadcast-allowed type — the narrower policy must catch it
		$fields = $this->fieldError($this->upload('notes.txt', 'hello'));
		self::assertArrayHasKey('attachment', $fields);
		self::assertStringContainsString('PDF, JPG or PNG', $fields['attachment']);
	}

	public function testExecutableRejected(): void
	{
		$fields = $this->fieldError($this->upload('run.exe', "MZ\x90\x00"));
		self::assertArrayHasKey('attachment', $fields);
	}

	public function testDoubleExtensionPhpRejected(): void
	{
		// evil.php fails the gate allowlist outright; evil.php.pdf must
		// still carry real PDF magic or the sniffer rejects it
		self::assertArrayHasKey('attachment',
			$this->fieldError($this->upload('evil.php', "<?php echo 1;")));
		self::assertArrayHasKey('attachment',
			$this->fieldError($this->upload('evil.php.pdf', "<?php echo 1;")));
	}

	public function testMagicMismatchRemappedToAttachmentField(): void
	{
		// gate throws keyed 'file' — the wire contract demands 'attachment'
		$fields = $this->fieldError($this->upload('fake.pdf', "PK\x03\x04zip"));
		self::assertArrayHasKey('attachment', $fields);
		self::assertArrayNotHasKey('file', $fields);
	}

	public function testInfectedVerdictRefused(): void
	{
		$av = $this->createMock(AvScanService::class);
		$av->method('scan')->willReturn('infected');
		$factory = $this->createMock(IAppData::class);
		$factory->method('getFolder')->willReturn($this->dir);
		$svc = new BroadcastAttachmentService(
			$this->createMock(IDBConnection::class), $factory,
			new UploadGateService(), $av);
		try {
			$svc->store($this->upload('x.pdf', '%PDF-1.4'));
			self::fail('infected upload accepted');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('attachment', $e->getFields());
		}
		self::assertSame([], $this->written);
	}

	public function testUnscannedFailsClosed(): void
	{
		// AV enabled but engine errored → refuse, never degrade to clean
		$av = $this->createMock(AvScanService::class);
		$av->method('scan')->willReturn('unscanned');
		$factory = $this->createMock(IAppData::class);
		$factory->method('getFolder')->willReturn($this->dir);
		$svc = new BroadcastAttachmentService(
			$this->createMock(IDBConnection::class), $factory,
			new UploadGateService(), $av);
		try {
			$svc->store($this->upload('x.pdf', '%PDF-1.4'));
			self::fail('unscanned upload accepted');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('attachment', $e->getFields());
		}
	}

	public function testFilenameInjectionStripped(): void
	{
		// MOM-05 — CR/LF/header smuggling must never reach the mail header
		$r = $this->svc->store($this->upload(
			"evil\r\nBcc: all@x.test.pdf", "%PDF-1.4"));
		self::assertDoesNotMatchRegularExpression('/[\r\n]/', $r['name']);
	}

	public function testMultiFileUploadRejected(): void
	{
		// attachment[] sends array-shaped fields — the contract is one file
		$f = $this->upload('a.pdf', '%PDF-1.4');
		$f['name'] = ['a.pdf', 'b.pdf'];
		$fields = $this->fieldError($f);
		self::assertArrayHasKey('attachment', $fields);
		self::assertStringContainsString('one file', $fields['attachment']);
	}

	public function testMalformedRefReadReturnsNull(): void
	{
		self::assertNull($this->svc->read('not-a-ref'));
		self::assertNull($this->svc->read('../etc/passwd'));
	}
}
