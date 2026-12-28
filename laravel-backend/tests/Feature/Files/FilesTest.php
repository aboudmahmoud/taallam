<?php

declare(strict_types=1);

use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\Files\Http\Controllers\FilesController;
use App\Modules\Files\Scanning\ClamAvScanner;
use App\Modules\Files\Scanning\ContentSniffer;
use App\Modules\Files\Scanning\MalwareScanner;
use App\Modules\Files\Scanning\ScanResult;
use App\Modules\Files\Storage\FileStorage;
use App\Modules\Files\Storage\StreamCipher;
use App\Platform\Crypto\FieldEncryptor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Tests\Support\Identity\Accounts;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

const FILES_PDF = "%PDF-1.7\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\nسري";

beforeEach(function (): void {
    $this->filesRoot = sys_get_temp_dir().'/taallam-files-'.bin2hex(random_bytes(6));
    config(['taallam.files.root' => $this->filesRoot]);
});

afterEach(function (): void {
    File::deleteDirectory($this->filesRoot);
});

/** Ticket + PUT; returns the file id. */
function uploadFile(array $auth, string $name, string $mime, string $content, string $purpose = 'DOCUMENT'): string
{
    $ticket = test()->postJson('/api/v1/files', ['fileName' => $name, 'mime' => $mime, 'size' => strlen($content), 'purpose' => $purpose], $auth)->assertCreated();
    expect(array_keys($ticket->json()))->toBe(['fileId', 'uploadUrl', 'method', 'headers', 'expiresAt'])
        ->and($ticket->json('method'))->toBe('PUT')
        ->and($ticket->json('headers'))->toBe(['Content-Type' => $mime]);
    test()->call('PUT', $ticket->json('uploadUrl'), [], [], [], test()->transformHeadersToServerVars($auth + ['Content-Type' => $mime]), $content)
        ->assertOk()->assertJsonPath('status', 'READY');

    return $ticket->json('fileId');
}

/** @return array<string, string> */
function fileAuth(array $signedIn): array
{
    return ['Authorization' => 'Bearer '.$signedIn['token']];
}

it('encrypts uploads at rest and serves them only through a signed link', function (): void {
    $owner = fileAuth(Accounts::signedIn(['common:file:upload']));
    $id = uploadFile($owner, 'تقرير.pdf', 'application/pdf', FILES_PDF);

    $info = $this->getJson("/api/v1/files/{$id}", $owner)->assertOk();
    expect(array_keys($info->json()))->toBe(['id', 'fileName', 'mime', 'size', 'status', 'downloadUrl', 'expiresAt'])
        ->and($info->json('fileName'))->toBe('تقرير.pdf')
        ->and($info->json('size'))->toBe(strlen(FILES_PDF));
    $link = $info->json('downloadUrl');
    expect($link)->toMatch('#/api/v1/files/'.$id.'/content\?t=[0-9a-f-]{36}&exp=\d+&sig=[A-Za-z0-9_-]{43}$#');

    $ok = $this->get($link)->assertOk();
    expect($ok->streamedContent())->toBe(FILES_PDF)
        ->and($ok->headers->get('Cache-Control'))->toContain('no-store')
        ->and($ok->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($ok->headers->get('Content-Disposition'))->toBe('attachment; filename="=?UTF-8?Q?=D8=AA=D9=82=D8=B1=D9=8A=D8=B1.pdf?="; filename*=UTF-8\'\'%D8%AA%D9%82%D8%B1%D9%8A%D8%B1.pdf')
        ->and(FilesController::attachment('my report_v2 (1)=?.pdf'))->toBe('attachment; filename="=?UTF-8?Q?my_report=5Fv2_(1)=3D=3F.pdf?="; filename*=UTF-8\'\'my%20report_v2%20%281%29%3D%3F.pdf');

    // Changing any part of the link breaks the signature.
    $this->get((string) preg_replace('/sig=[^&]+/', 'sig=AAAA', $link))->assertNotFound();
    $this->get((string) preg_replace('/exp=\d+/', 'exp=9999999999', $link))->assertNotFound();
    $this->get(str_replace('/content?', '/content?x=1&', explode('&sig=', $link)[0]))->assertNotFound();
    $this->travel(6)->minutes();
    $this->get($link)->assertNotFound();
    $this->travelBack();

    // Nothing on disk contains the plaintext, and the blob is the v2 format.
    $blobs = array_values(array_filter(File::allFiles($this->filesRoot), fn (SplFileInfo $f): bool => str_contains($f->getPathname(), $id)));
    expect($blobs)->toHaveCount(1);
    $raw = File::get($blobs[0]->getPathname());
    expect($raw)->not->toContain('%PDF')->and($raw[0])->toBe("\x02");
    expect(str_replace('\\', '/', $blobs[0]->getPathname()))->toMatch('#/tenants/[0-9a-f-]{36}/document/\d{4}/\d{2}/'.$id.'$#');
});

it('hides files from other tenants and other users, and closes a ticket after its upload', function (): void {
    $a = Accounts::signedIn(['common:file:upload']);
    $owner = fileAuth($a);
    $stranger = fileAuth(Accounts::signedIn(['*']));
    $id = uploadFile($owner, 'a.pdf', 'application/pdf', FILES_PDF);
    $this->getJson("/api/v1/files/{$id}", $stranger)->assertNotFound();

    // Same tenant, another user without view-any: 404; with common:file:view-any: visible.
    $colleague = Accounts::user($a['tenant']->id);
    $plain = Accounts::signIn($a['tenant']->id, $colleague->id, Accounts::assign($a['tenant']->id, $colleague->id, Accounts::role($a['tenant']->id, 'clerk', ['common:file:upload'])->id)->id);
    $this->getJson("/api/v1/files/{$id}", ['Authorization' => 'Bearer '.$plain['token']])->assertNotFound();
    $viewer = Accounts::user($a['tenant']->id);
    $any = Accounts::signIn($a['tenant']->id, $viewer->id, Accounts::assign($a['tenant']->id, $viewer->id, Accounts::role($a['tenant']->id, 'auditor', ['common:file:view-any'])->id)->id);
    $this->getJson("/api/v1/files/{$id}", ['Authorization' => 'Bearer '.$any['token']])->assertOk();

    $this->call('PUT', "/api/v1/files/{$id}/content", [], [], [], $this->transformHeadersToServerVars($owner + ['Content-Type' => 'application/pdf']), FILES_PDF)
        ->assertStatus(409)->assertJsonPath('code', 'upload-closed');
});

it('enforces the declared size, the type, the checksum and the content signature', function (): void {
    $owner = fileAuth(Accounts::signedIn(['common:file:upload']));
    $put = fn (string $id, string $content) => $this->call('PUT', "/api/v1/files/{$id}/content", [], [], [], $this->transformHeadersToServerVars($owner + ['Content-Type' => 'application/pdf']), $content);

    $small = $this->postJson('/api/v1/files', ['fileName' => 'a.pdf', 'mime' => 'application/pdf', 'size' => 10, 'purpose' => 'DOCUMENT'], $owner)->assertCreated()->json('fileId');
    $put($small, FILES_PDF)->assertStatus(422)->assertJsonPath('code', 'file-rejected')->assertJsonPath('detail', 'The file was rejected: content is larger than declared');
    expect(DB::table('files_file_object')->where('id', $small)->value('status'))->toBe('REJECTED');
    $put($small, FILES_PDF)->assertStatus(409);

    $this->postJson('/api/v1/files', ['fileName' => 'x.exe', 'mime' => 'application/x-msdownload', 'size' => 10, 'purpose' => 'DOCUMENT'], $owner)
        ->assertStatus(422)->assertJsonPath('code', 'file-type-not-allowed');
    $this->postJson('/api/v1/files', ['fileName' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 10, 'purpose' => 'GENERATED'], $owner)
        ->assertStatus(400)->assertJsonPath('code', 'invalid-request');
    $this->postJson('/api/v1/files', ['fileName' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 104_857_601, 'purpose' => 'DOCUMENT'], $owner)->assertStatus(400);
    $this->postJson('/api/v1/files', ['fileName' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 10, 'purpose' => 'NOPE'], $owner)->assertStatus(400);

    $fake = $this->postJson('/api/v1/files', ['fileName' => 'evil.pdf', 'mime' => 'application/pdf', 'size' => 10, 'purpose' => 'DOCUMENT'], $owner)->json('fileId');
    $put($fake, "MZ\x90\x00binary..")->assertStatus(422)->assertJsonPath('detail', 'The file was rejected: content does not match application/pdf');

    $sum = $this->postJson('/api/v1/files', ['fileName' => 'a.pdf', 'mime' => 'application/pdf', 'size' => strlen(FILES_PDF), 'purpose' => 'DOCUMENT', 'sha256' => str_repeat('A', 64)], $owner)->json('fileId');
    $put($sum, FILES_PDF)->assertStatus(422)->assertJsonPath('detail', 'The file was rejected: checksum mismatch');
    $good = $this->postJson('/api/v1/files', ['fileName' => '../../b.pdf', 'mime' => 'application/pdf', 'size' => strlen(FILES_PDF), 'purpose' => 'DOCUMENT', 'sha256' => strtoupper(hash('sha256', FILES_PDF))], $owner)->json('fileId');
    $put($good, FILES_PDF)->assertOk()->assertJsonPath('fileName', 'b.pdf');

    expect(File::allFiles($this->filesRoot))->toHaveCount(1);
});

it('rejects infected uploads through the scanner port', function (): void {
    app()->instance(MalwareScanner::class, new class implements MalwareScanner
    {
        public function scan($content): ScanResult
        {
            return str_contains((string) stream_get_contents($content), 'EICAR') ? ScanResult::infected('Eicar-Test-Signature') : ScanResult::clean();
        }
    });
    $owner = fileAuth(Accounts::signedIn(['common:file:upload']));
    $bad = '%PDF-1.4 EICAR';
    $id = $this->postJson('/api/v1/files', ['fileName' => 'v.pdf', 'mime' => 'application/pdf', 'size' => strlen($bad), 'purpose' => 'DOCUMENT'], $owner)->json('fileId');
    $this->call('PUT', "/api/v1/files/{$id}/content", [], [], [], $this->transformHeadersToServerVars($owner + ['Content-Type' => 'application/pdf']), $bad)
        ->assertStatus(422)->assertJsonPath('detail', 'The file was rejected: malware detected');
    expect(File::allFiles($this->filesRoot))->toBe([]);
    uploadFile($owner, 'ok.pdf', 'application/pdf', FILES_PDF);
});

it('reads v1 blobs written by the Kotlin backend and streams large v2 content in chunks', function (): void {
    $cipher = new StreamCipher(resolve(FieldEncryptor::class)->derivedKey('files'));
    $plain = random_bytes(StreamCipher::CHUNK * 2 + 17);

    // v1: 0x01 | IV | AES-256-GCM ciphertext | tag, under HMAC-SHA256(fieldKey, "files").
    $in = fopen('php://memory', 'w+b');
    fwrite($in, $cipher->encryptV1($plain, random_bytes(12)));
    rewind($in);
    $out = fopen('php://memory', 'w+b');
    $cipher->decrypt($in, $out);
    rewind($out);
    expect(stream_get_contents($out))->toBe($plain);

    // v2 round trip through the storage, and a truncated blob fails.
    $storage = resolve(FileStorage::class);
    $src = fopen('php://memory', 'w+b');
    fwrite($src, $plain);
    rewind($src);
    $seen = 0;
    expect($storage->put('tenants/t/document/2026/01/x', $src, strlen($plain), function (string $c) use (&$seen): void {
        $seen += strlen($c);
    }))->toBe(strlen($plain))->and($seen)->toBe(strlen($plain));
    expect(stream_get_contents($storage->get('tenants/t/document/2026/01/x')))->toBe($plain);
    $path = $this->filesRoot.'/tenants/t/document/2026/01/x';
    file_put_contents($path, substr((string) file_get_contents($path), 0, -100));
    expect(fn () => $storage->get('tenants/t/document/2026/01/x'))->toThrow(RuntimeException::class);
    expect(fn () => $storage->get('../etc/passwd'))->toThrow(InvalidArgumentException::class);
});

it('stores generated files and hands out links through the module api', function (): void {
    $a = Accounts::signedIn(['common:file:upload']);
    $stored = Accounts::in($a['tenant']->id, fn () => resolve(FilesApi::class)->store('report.csv', 'text/csv', FilePurpose::Generated, "a,b\n1,2\n"));
    expect($stored->size)->toBe(8)->and($stored->status->value)->toBe('READY')->and($stored->sha256)->toBe(hash('sha256', "a,b\n1,2\n"));
    $link = Accounts::in($a['tenant']->id, fn () => resolve(FilesApi::class)->signedUrl($stored->id));
    expect($this->get((string) $link)->assertOk()->streamedContent())->toBe("a,b\n1,2\n");
});

it('sniffs content and parses clamd replies like the Kotlin scanner', function (): void {
    expect(ContentSniffer::check('application/pdf', '%PDF-1.7'))->toBeNull()
        ->and(ContentSniffer::check('image/png', "\x89PNG\r\n"))->toBeNull()
        ->and(ContentSniffer::check('video/mp4', "\0\0\0\x18ftypmp42"))->toBeNull()
        ->and(ContentSniffer::check('video/mp4', 'nothing at all'))->toBe('content is not MP4')
        ->and(ContentSniffer::check('text/csv', "a,b\n\xD8"))->toBeNull()
        ->and(ContentSniffer::check('text/csv', "a\0b"))->toBe('binary content declared as text')
        ->and(ContentSniffer::check('text/plain', "\xFF\xFE\xFD\xFC\xFB"))->toBe('text is not UTF-8')
        ->and(ContentSniffer::check('application/x-sh', '#!'))->toBe('type application/x-sh is not accepted');

    expect(ClamAvScanner::parse('stream: OK')->isClean())->toBeTrue()
        ->and(ClamAvScanner::parse('stream: Eicar-Test-Signature FOUND')->signature)->toBe('Eicar-Test-Signature')
        ->and(fn (): ScanResult => ClamAvScanner::parse('INSTREAM size limit exceeded. ERROR'))->toThrow(RuntimeException::class);

    // The TCP client speaks INSTREAM to a fake clamd in another process.
    $script = tempnam(sys_get_temp_dir(), 'clamd');
    file_put_contents($script, <<<'PHP'
        <?php
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($server, false);
        echo substr($name, strrpos($name, ':') + 1), "\n";
        $conn = stream_socket_accept($server, 10);
        $cmd = fread($conn, 10);
        $body = '';
        while (($n = unpack('N', fread($conn, 4))[1]) !== 0) {
            $chunk = '';
            while (strlen($chunk) < $n) {
                $chunk .= fread($conn, $n - strlen($chunk));
            }
            $body .= $chunk;
        }
        fwrite($conn, $cmd === "zINSTREAM\0" && $body === 'X5O!EICAR' ? "stream: Eicar-Test-Signature FOUND\0" : "stream: OK\0");
        fclose($conn);
        PHP);
    $process = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w']], $pipes);
    $port = (int) trim((string) fgets($pipes[1]));
    $content = fopen('php://memory', 'w+b');
    fwrite($content, 'X5O!EICAR');
    rewind($content);
    $result = (new ClamAvScanner('127.0.0.1', $port, 5))->scan($content);
    fclose($pipes[1]);
    proc_close($process);
    File::delete($script);
    expect($result->signature)->toBe('Eicar-Test-Signature');
});
