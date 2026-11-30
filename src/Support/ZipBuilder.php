<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Writes a standard ZIP archive (deflate, UTF-8 names) using only zlib, for hosts where the
 * "zip" PHP extension is not installed. Entries are compressed as they are added.
 */
final class ZipBuilder
{
    /** @var resource */
    private $out;
    /** @var list<array{name:string,crc:int,csize:int,usize:int,offset:int,method:int}> */
    private array $entries = [];
    private int $dosTime;
    private int $dosDate;

    public function __construct()
    {
        $this->out = fopen('php://temp/maxmemory:8388608', 'w+b');
        $t = getdate();
        $this->dosTime = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
        $this->dosDate = ((max(1980, $t['year']) - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];
    }

    public function addString(string $name, string $data): void
    {
        $in = fopen('php://memory', 'w+b');
        fwrite($in, $data);
        $this->addStream($name, $in);
        fclose($in);
    }

    /** @param resource $in read from the start to the end */
    public function addStream(string $name, $in): void
    {
        rewind($in);
        $crc = hash_init('crc32b');
        $usize = 0;
        $packed = fopen('php://temp/maxmemory:8388608', 'w+b');
        $deflate = function_exists('deflate_init') ? deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]) : false;
        while (!feof($in)) {
            $chunk = (string) fread($in, 262144);
            if ($chunk === '') {
                continue;
            }
            hash_update($crc, $chunk);
            $usize += strlen($chunk);
            fwrite($packed, $deflate ? (string) deflate_add($deflate, $chunk, ZLIB_NO_FLUSH) : $chunk);
        }
        if ($deflate) {
            fwrite($packed, (string) deflate_add($deflate, '', ZLIB_FINISH));
        }
        $csize = (int) ftell($packed);
        $entry = [
            'name' => $name,
            'crc' => (int) hexdec(hash_final($crc)),
            'csize' => $csize,
            'usize' => $usize,
            'offset' => (int) ftell($this->out),
            'method' => $deflate ? 8 : 0,
        ];
        fwrite($this->out, pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $entry['method'], $this->dosTime, $this->dosDate,
            $entry['crc'], $csize, $usize, strlen($name), 0) . $name);
        rewind($packed);
        stream_copy_to_stream($packed, $this->out);
        fclose($packed);
        $this->entries[] = $entry;
    }

    /** Write the central directory and return the archive bytes. */
    public function finish(): string
    {
        $cdOffset = (int) ftell($this->out);
        foreach ($this->entries as $e) {
            fwrite($this->out, pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $e['method'], $this->dosTime, $this->dosDate,
                $e['crc'], $e['csize'], $e['usize'], strlen($e['name']), 0, 0, 0, 0, 0, $e['offset']) . $e['name']);
        }
        $cdSize = (int) ftell($this->out) - $cdOffset;
        $n = count($this->entries);
        fwrite($this->out, pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, $cdSize, $cdOffset, 0));
        rewind($this->out);
        $bytes = (string) stream_get_contents($this->out);
        fclose($this->out);
        return $bytes;
    }
}
