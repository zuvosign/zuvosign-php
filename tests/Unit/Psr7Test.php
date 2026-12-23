<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Unit;

use ZuvoSign\Http\Psr7\HttpFactory;
use ZuvoSign\Http\Psr7\Request;
use ZuvoSign\Http\Psr7\Response;
use ZuvoSign\Http\Psr7\Stream;
use ZuvoSign\Http\Psr7\Uri;
use ZuvoSign\Internal\Files;
use ZuvoSign\Internal\LoadedFile;
use ZuvoSign\Internal\MultipartStream;
use ZuvoSign\Tests\Support\TestCase;

final class Psr7Test extends TestCase
{
    public function testUri(): void
    {
        $u = new Uri('HTTPs://api.zuvosign.com:443/v1/envelopes?limit=5#top');
        self::assertSame('https', $u->getScheme());
        self::assertNull($u->getPort());
        self::assertSame('/v1/envelopes', $u->getPath());
        self::assertSame('limit=5', $u->getQuery());
        self::assertSame('https://api.zuvosign.com/v1/envelopes?limit=5#top', (string) $u);
        self::assertSame('http://[::1]:4000/x', (string) new Uri('http://[::1]:4000/x'));
        self::assertSame('http://localhost:8080', (string) (new Uri('http://localhost'))->withPort(8080));
        self::assertSame('https://u:p@h', (string) (new Uri('https://h'))->withUserInfo('u', 'p'));
    }

    public function testHeadersAreCaseInsensitiveAndImmutable(): void
    {
        $r = new Request('POST', 'https://api.zuvosign.com/v1/envelopes', ['X-One' => '1']);
        $r2 = $r->withHeader('content-type', 'application/json')->withAddedHeader('X-ONE', '2');
        self::assertSame(['1'], $r->getHeader('x-one'));
        self::assertSame(['1', '2'], $r2->getHeader('x-one'));
        self::assertSame('application/json', $r2->getHeaderLine('Content-Type'));
        self::assertSame('api.zuvosign.com', $r2->getHeaderLine('Host'));
        self::assertFalse($r2->withoutHeader('CONTENT-TYPE')->hasHeader('content-type'));
        self::assertSame('/v1/envelopes', $r2->getRequestTarget());
        $this->expectException(\InvalidArgumentException::class);
        $r->withHeader('X-Bad', "a\r\nInjected: yes");
    }

    public function testResponseAndStream(): void
    {
        $f = new HttpFactory();
        $res = $f->createResponse(404, 'Not Found')->withBody($f->createStream('hello'));
        self::assertSame(404, $res->getStatusCode());
        self::assertSame('Not Found', $res->getReasonPhrase());
        self::assertSame('hello', (string) $res->getBody());
        self::assertSame(5, $res->getBody()->getSize());
        $s = Stream::fromString('abcdef');
        self::assertSame('abc', $s->read(3));
        self::assertSame(3, $s->tell());
        self::assertSame('def', $s->getContents());
        self::assertTrue($s->eof());
        $s->rewind();
        self::assertSame('abcdef', $s->getContents());
        $s->close();
        $this->expectException(\RuntimeException::class);
        $s->read(1);
    }

    public function testResponseStatusRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Response(99);
    }

    public function testMultipartStreamReadsAcrossPartsAndRewinds(): void
    {
        $files = [new LoadedFile('a.pdf', Stream::fromString('AAAA'), 4, true), new LoadedFile('b.png', Stream::fromString('BB'), 2, true)];
        $m = new MultipartStream('{"t":1}', $files, 'zuvosign-fixed');
        $whole = "--zuvosign-fixed\r\nContent-Disposition: form-data; name=\"data\"\r\n\r\n{\"t\":1}\r\n"
            . "--zuvosign-fixed\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.pdf\"\r\nContent-Type: application/pdf\r\n\r\nAAAA\r\n"
            . "--zuvosign-fixed\r\nContent-Disposition: form-data; name=\"file\"; filename=\"b.png\"\r\nContent-Type: image/png\r\n\r\nBB\r\n"
            . "--zuvosign-fixed--\r\n";
        self::assertSame(\strlen($whole), $m->getSize());
        $read = '';
        while (!$m->eof()) {
            $read .= $m->read(7);
        }
        self::assertSame($whole, $read);
        self::assertSame(\strlen($whole), $m->tell());
        self::assertSame($whole, (string) $m);
        self::assertSame('multipart/form-data; boundary=zuvosign-fixed', $m->contentType());
        $m->close();
        self::assertSame('AAAA', (string) $files[0]->stream, 'closing the body leaves the file streams to their owner');
        Files::close($files);
    }
}
