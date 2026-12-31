<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/ConfigurationCapture.php';
require_once __DIR__.'/CommandCompiler.php';
require_once __DIR__.'/RecordingMediaManifest.php';
require_once __DIR__.'/RecordingMediaArchive.php';

/** Validates an export-media ZIP in place; it never extracts or installs files. */
final class RecordingMediaArchiveInspector
{
    private const MAX_ARCHIVE_BYTES=285212672;
    private const MAX_INDEX_BYTES=1048576;
    private const CHUNK_BYTES=65536;

    public function inspect(string $archivePath): array
    {
        if ($archivePath==='' || strpos($archivePath,"\0")!==false || strlen($archivePath)>4096 || is_link($archivePath)) {
            throw new \InvalidArgumentException('A regular local media archive is required.');
        }
        $before=@lstat($archivePath);
        if (!is_array($before) || ($before['mode']&0170000)!==0100000 || $before['size']<22 || $before['size']>self::MAX_ARCHIVE_BYTES) {
            throw new \InvalidArgumentException('Media archive is missing, unsafe, or oversized.');
        }
        $handle=@fopen($archivePath,'rb');
        if ($handle===false) { throw new \RuntimeException('Media archive cannot be read.'); }
        try {
            $opened=fstat($handle);
            if (!is_array($opened) || $opened['dev']!==$before['dev'] || $opened['ino']!==$before['ino']) {
                throw new \InvalidArgumentException('Media archive changed while opening.');
            }
            $bytes=stream_get_contents($handle,self::MAX_ARCHIVE_BYTES+1);
            $after=fstat($handle);
            if (!is_string($bytes) || strlen($bytes)!==$before['size'] || strlen($bytes)>self::MAX_ARCHIVE_BYTES
                || !is_array($after) || $after['dev']!==$before['dev'] || $after['ino']!==$before['ino']) {
                throw new \InvalidArgumentException('Media archive changed or exceeds its byte limit.');
            }
        } finally { fclose($handle); }
        $entries=$this->parseZip($bytes);
        if (!isset($entries['capture-media.json'],$entries['archive-index.json'])) {
            throw new \InvalidArgumentException('Media archive is missing required metadata.');
        }
        $captureEnvelope=$this->validateEnvelope($entries['capture-media.json']['metadata']);
        $index=$this->validateIndex($entries['archive-index.json']['metadata']);
        $validatedIndex=[];
        foreach ($index['indexed_files'] as $item) {
            $path=$item['path'];
            if ($path==='archive-index.json' || isset($validatedIndex[$path])) {
                throw new \InvalidArgumentException('Archive index contains duplicate or forbidden paths.');
            }
            $validatedIndex[$path]=$item;
        }
        if (count($validatedIndex)!==count($entries)-1 || !isset($validatedIndex['capture-media.json'])) {
            throw new \InvalidArgumentException('Archive contains unindexed files or incomplete index entries.');
        }
        $expectedAudio=$this->expectedAudio($captureEnvelope['manifest']);
        $verified=[]; $totalAudio=0; $audioCount=0;
        foreach ($entries as $path=>$entry) {
            if ($path==='archive-index.json') { continue; }
            if (!isset($validatedIndex[$path])) { throw new \InvalidArgumentException('Archive contains an unindexed file.'); }
            $item=$validatedIndex[$path];
            if ($entry['size_bytes']!==$item['size_bytes'] || !hash_equals($item['sha256'],$entry['sha256'])) {
                throw new \InvalidArgumentException('Archive index checksum or size mismatch.');
            }
            if ($path==='capture-media.json') {
                if ($entry['size_bytes']>2097152) { throw new \InvalidArgumentException('Embedded capture-media envelope exceeds its limit.'); }
                $verified[]=['path'=>$path,'sha256'=>$entry['sha256'],'size_bytes'=>$entry['size_bytes'],'type'=>'capture-media'];
                continue;
            }
            $audio=$expectedAudio[$path]??null;
            if (!is_array($audio) || ($item['displayname']??null)!==$audio['displayname']
                || ($item['reference']??null)!==$audio['reference'] || ($item['language']??null)!==$audio['language']
                || ($item['format']??null)!==$audio['format'] || $entry['size_bytes']>RecordingMediaArchive::MAX_FILE_BYTES
                || $entry['size_bytes']!==$audio['size_bytes'] || !hash_equals($audio['sha256'],$entry['sha256'])) {
                throw new \InvalidArgumentException('Archive contains unapproved or malformed audio inventory.');
            }
            $totalAudio+=$entry['size_bytes'];
            if ($totalAudio>RecordingMediaArchive::MAX_AUDIO_BYTES) { throw new \InvalidArgumentException('Archive decompressed audio exceeds its aggregate limit.'); }
            ++$audioCount;
            $verified[]=['path'=>$path,'sha256'=>$entry['sha256'],'size_bytes'=>$entry['size_bytes'],'type'=>'audio',
                'displayname'=>$audio['displayname'],'reference'=>$audio['reference'],'language'=>$audio['language'],'format'=>$audio['format']];
        }
        if (count($entries)>RecordingMediaArchive::MAX_FILES || $audioCount<1) {
            throw new \InvalidArgumentException('Archive file count or selected audio inventory is incomplete.');
        }
        return ['status'=>'archive_valid','configuration_capture'=>$captureEnvelope['capture'],'media_manifest'=>$captureEnvelope['manifest'],
            'recording_ids'=>$captureEnvelope['manifest']['recording_ids']??null,
            'inventory'=>$verified,'files'=>count($entries),'audio_bytes'=>$totalAudio,'archive_sha256'=>hash('sha256',$bytes)];
    }

    /** Return one audio payload only after revalidating the full archive and its expected inventory record. */
    public function readVerifiedAudio(string $archivePath,string $expectedArchiveHash,array $expectedFile): string
    {
        $inspection=$this->inspect($archivePath);
        if (!is_string($expectedArchiveHash) || !hash_equals($expectedArchiveHash,$inspection['archive_sha256'])
            || ($expectedFile['type']??null)!=='audio' || !is_string($expectedFile['path']??null)) {
            throw new \InvalidArgumentException('Archive changed or audio payload is not in the approved inventory.');
        }
        $before=@lstat($archivePath); $handle=@fopen($archivePath,'rb');
        if (!is_array($before) || $handle===false) { throw new \RuntimeException('Media archive cannot be reopened safely.'); }
        try {
            $opened=fstat($handle);
            if (!is_array($opened) || $opened['dev']!==$before['dev'] || $opened['ino']!==$before['ino']) {
                throw new \InvalidArgumentException('Media archive changed before payload read.');
            }
            $bytes=stream_get_contents($handle,self::MAX_ARCHIVE_BYTES+1);
            $after=fstat($handle);
            if (!is_string($bytes) || strlen($bytes)!==$before['size'] || !is_array($after)
                || $after['dev']!==$before['dev'] || $after['ino']!==$before['ino']
                || !hash_equals($expectedArchiveHash,hash('sha256',$bytes))) {
                throw new \InvalidArgumentException('Media archive changed during payload read.');
            }
        } finally { fclose($handle); }
        $entries=$this->parseZip($bytes,$expectedFile['path']);
        $entry=$entries[$expectedFile['path']]??null;
        if (!is_array($entry) || $entry['size_bytes']!==($expectedFile['size_bytes']??null)
            || !is_string($expectedFile['sha256']??null) || !hash_equals($expectedFile['sha256'],$entry['sha256'])
            || !is_string($entry['data']??null)) {
            throw new \InvalidArgumentException('Approved archive payload failed verification.');
        }
        return $entry['data'];
    }

    private function parseZip(string $bytes,?string $retainPath=null): array
    {
        $length=strlen($bytes); $tailStart=max(0,$length-65557); $tail=substr($bytes,$tailStart);
        $eocdPosition=strrpos($tail,"PK\x05\x06");
        if ($eocdPosition===false) { throw new \InvalidArgumentException('Malformed ZIP end record.'); }
        $eocdOffset=$tailStart+$eocdPosition;
        if ($eocdOffset+22!==$length) { throw new \InvalidArgumentException('ZIP comments and trailing data are not supported.'); }
        $eocd=unpack('Vsignature/vdisk/vcentral_disk/ventries_disk/ventries/Vcentral_size/Vcentral_offset/vcomment',substr($bytes,$eocdOffset,22));
        if (!$eocd || $eocd['disk']!==0 || $eocd['central_disk']!==0 || $eocd['entries_disk']!==$eocd['entries']
            || $eocd['entries']<1 || $eocd['entries']>RecordingMediaArchive::MAX_FILES
            || $eocd['central_offset']+$eocd['central_size']!==$eocdOffset) {
            throw new \InvalidArgumentException('Unsupported or inconsistent ZIP directory.');
        }
        $centralOffset=$eocd['central_offset']; $cursor=$centralOffset; $central=[]; $seen=[];
        for ($i=0;$i<$eocd['entries'];++$i) {
            if ($cursor+46>$eocdOffset || substr($bytes,$cursor,4)!=="PK\x01\x02") { throw new \InvalidArgumentException('Malformed ZIP central directory.'); }
            $header=unpack('Vsignature/vmade/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Voffset',substr($bytes,$cursor,46));
            $recordLength=46+$header['name']+$header['extra']+$header['comment'];
            if ($header['disk']!==0 || $header['name']<1 || $cursor+$recordLength>$eocdOffset
                || $header['compressed']===0xffffffff || $header['size']===0xffffffff || $header['offset']===0xffffffff
                || $header['flags']!==0x0800 || !in_array($header['method'],[0,8],true)) {
                throw new \InvalidArgumentException('Unsupported ZIP entry features.');
            }
            $name=substr($bytes,$cursor+46,$header['name']);
            $this->validatePath($name);
            if (isset($seen[$name])) { throw new \InvalidArgumentException('ZIP contains duplicate paths.'); }
            $seen[$name]=true;
            $host=($header['made']>>8)&0xff; $mode=($header['external']>>16)&0xffff;
            if ($host===3 && ($mode&0170000)!==0100000) { throw new \InvalidArgumentException('ZIP contains a symbolic link or non-regular file.'); }
            $central[]=['path'=>$name,'flags'=>$header['flags'],'method'=>$header['method'],'crc'=>$header['crc'],
                'compressed'=>$header['compressed'],'size'=>$header['size'],'offset'=>$header['offset']];
            $cursor+=$recordLength;
        }
        if ($cursor!==$eocdOffset || count($central)!==$eocd['entries']) { throw new \InvalidArgumentException('ZIP central directory has trailing or missing entries.'); }
        $ordered=$central; usort($ordered,static function($a,$b){return $a['offset']<=>$b['offset'];});
        $localCursor=0; $result=[];
        foreach ($ordered as $entry) {
            if ($entry['offset']!==$localCursor || $localCursor+30>$centralOffset || substr($bytes,$localCursor,4)!=="PK\x03\x04") {
                throw new \InvalidArgumentException('ZIP local entries are overlapping, sparse, or malformed.');
            }
            $local=unpack('Vsignature/vneeded/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vname/vextra',substr($bytes,$localCursor,30));
            $name=substr($bytes,$localCursor+30,$local['name']);
            if ($local['flags']!==$entry['flags'] || $local['method']!==$entry['method'] || $local['crc']!==$entry['crc']
                || $local['compressed']!==$entry['compressed'] || $local['size']!==$entry['size'] || $name!==$entry['path']) {
                throw new \InvalidArgumentException('ZIP local and central entry metadata disagree.');
            }
            $dataOffset=$localCursor+30+$local['name']+$local['extra'];
            $dataEnd=$dataOffset+$entry['compressed'];
            if ($dataOffset>$centralOffset || $dataEnd>$centralOffset) { throw new \InvalidArgumentException('ZIP entry data exceeds archive bounds.'); }
            $metadata=in_array($entry['path'],['capture-media.json','archive-index.json'],true);
            $max=$entry['path']==='capture-media.json'?2097152:
                ($entry['path']==='archive-index.json'?self::MAX_INDEX_BYTES:RecordingMediaArchive::MAX_FILE_BYTES);
            $entryResult=$this->hashEntry($bytes,$dataOffset,$entry,$metadata || $entry['path']===$retainPath,$max);
            $entryResult['metadata']=$entryResult['metadata']??null;
            $result[$entry['path']]=$entryResult;
            $localCursor=$dataEnd;
        }
        if ($localCursor!==$centralOffset) { throw new \InvalidArgumentException('ZIP contains data not represented by its directory.'); }
        return $result;
    }

    private function hashEntry(string $bytes,int $offset,array $entry,bool $retain,int $max): array
    {
        $inflate=$entry['method']===8?@inflate_init(ZLIB_ENCODING_RAW):null;
        if ($entry['method']===8 && $inflate===false) { throw new \InvalidArgumentException('Deflate decoder is unavailable.'); }
        $sha=hash_init('sha256'); $crc=hash_init('crc32b'); $actual=0; $metadata=''; $consumed=0;
        while ($consumed<$entry['compressed']) {
            $chunkLength=min(self::CHUNK_BYTES,$entry['compressed']-$consumed);
            $chunk=substr($bytes,$offset+$consumed,$chunkLength); $consumed+=$chunkLength;
            if ($entry['method']===0) { $plain=$chunk; }
            else {
                try { $plain=@inflate_add($inflate,$chunk,$consumed===$entry['compressed']?ZLIB_FINISH:ZLIB_SYNC_FLUSH); }
                catch (\Throwable $error) { throw new \InvalidArgumentException('ZIP deflate stream is malformed.'); }
                if (!is_string($plain)) { throw new \InvalidArgumentException('ZIP deflate stream is malformed.'); }
            }
            $actual+=strlen($plain);
            if ($actual>$max || $actual>$entry['size']) { throw new \InvalidArgumentException('ZIP decompressed data exceeds declared or configured limits.'); }
            hash_update($sha,$plain); hash_update($crc,$plain);
            if ($retain) { $metadata.=$plain; }
        }
        if ($entry['compressed']===0 && $entry['method']===8) {
            try { $plain=@inflate_add($inflate,'',ZLIB_FINISH); }
            catch (\Throwable $error) { throw new \InvalidArgumentException('ZIP deflate stream is malformed.'); }
            if (!is_string($plain) || $plain!=='') { throw new \InvalidArgumentException('ZIP deflate stream is malformed.'); }
        }
        if ($entry['method']===8 && (inflate_get_status($inflate)!==ZLIB_STREAM_END
            || inflate_get_read_len($inflate)!==$entry['compressed'])) {
            throw new \InvalidArgumentException('ZIP deflate stream is incomplete or contains trailing data.');
        }
        $digest=hash_final($sha); $crcValue=hash_final($crc);
        if ($actual!==$entry['size'] || !hash_equals(sprintf('%08x',$entry['crc']),$crcValue)) {
            throw new \InvalidArgumentException('ZIP decompressed size or CRC does not match its directory.');
        }
        return ['sha256'=>$digest,'size_bytes'=>$actual,'metadata'=>$retain?$metadata:null,'data'=>$retain?$metadata:null];
    }

    private function validateEnvelope(string $input): array
    {
        $decoded=json_decode($input,false,32,JSON_THROW_ON_ERROR);
        if (!($decoded instanceof \stdClass) || ($decoded->schema??null)!==1
            || !isset($decoded->configuration_capture,$decoded->media_manifest)) {
            throw new \InvalidArgumentException('Embedded capture-media envelope is malformed.');
        }
        if (array_diff(array_keys(get_object_vars($decoded)),['schema','configuration_capture','media_manifest','recording_id_capture'])) {
            throw new \InvalidArgumentException('Embedded capture-media envelope has unknown fields.');
        }
        $captureInput=json_encode($decoded->configuration_capture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        $capture=(new ConfigurationCapture(new CommandCompiler()))->parse($captureInput);
        if ($capture['profile']!=='recordings') { throw new \InvalidArgumentException('Embedded capture must use the recordings profile.'); }
        $manifestInput=json_encode($decoded->media_manifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        $idCaptureInput=isset($decoded->recording_id_capture)
            ?json_encode($decoded->recording_id_capture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE):null;
        $manifest=(new RecordingMediaManifest())->parse($manifestInput,ConfigurationCapture::encode($capture),$idCaptureInput);
        return ['capture'=>$capture,'manifest'=>$manifest,'recording_id_capture'=>$idCaptureInput===null?null:json_decode($idCaptureInput,true,16,JSON_THROW_ON_ERROR)];
    }

    private function validateIndex(string $input): array
    {
        $index=json_decode($input,true,16,JSON_THROW_ON_ERROR);
        if (!is_array($index) || array_keys($index)!==['schema','archive_type','indexed_files']
            || $index['schema']!==1 || $index['archive_type']!=='orchestrator-custom-recording-media'
            || !is_array($index['indexed_files']) || !$index['indexed_files'] || count($index['indexed_files'])>RecordingMediaArchive::MAX_FILES-1) {
            throw new \InvalidArgumentException('Archive index is malformed or unsupported.');
        }
        foreach ($index['indexed_files'] as $item) {
            if (!is_array($item) || !is_string($item['path']??null) || !is_string($item['sha256']??null)
                || !preg_match('/^[a-f0-9]{64}$/D',$item['sha256']) || !is_int($item['size_bytes']??null) || $item['size_bytes']<0) {
                throw new \InvalidArgumentException('Archive index entry is malformed.');
            }
            $this->validatePath($item['path']);
            if ($item['path']==='capture-media.json') {
                if (array_keys($item)!==['path','sha256','size_bytes']) { throw new \InvalidArgumentException('Capture index record is malformed.'); }
            } else {
                $keys=['path','sha256','size_bytes','displayname','reference','language','format'];
                if (array_keys($item)!==$keys || !is_string($item['displayname']) || $item['displayname']===''
                    || !is_string($item['reference']) || !is_string($item['language']) || !is_string($item['format'])) {
                    throw new \InvalidArgumentException('Audio index record is malformed.');
                }
            }
        }
        return $index;
    }

    private function expectedAudio(array $manifest): array
    {
        $expected=[];
        foreach ($manifest['recordings'] as $recording) {
            $verification=$recording['verification'];
            foreach ($verification['references'] as $reference) {
                if (strpos($reference['reference'],'custom/')!==0) { continue; }
                foreach ($reference['formats'] as $format=>$variant) {
                    if ($variant['status']!=='available') { continue; }
                    $path='audio/'.$verification['language'].'/'.$reference['reference'].'.'.$format;
                    $this->validateAudioPath($path);
                    if (isset($expected[$path])) { throw new \InvalidArgumentException('Archive manifest contains ambiguous audio dependencies.'); }
                    $expected[$path]=['displayname'=>$recording['displayname'],'reference'=>$reference['reference'],
                        'language'=>$verification['language'],'format'=>$format,'sha256'=>$variant['sha256'],'size_bytes'=>$variant['size_bytes']];
                }
            }
        }
        return $expected;
    }

    private function validatePath(string $path): void
    {
        if ($path==='' || strlen($path)>1024 || strpos($path,"\\")!==false || strpos($path,"\0")!==false || $path[0]==='/') {
            throw new \InvalidArgumentException('Unsafe ZIP path.');
        }
        foreach (explode('/',$path) as $part) {
            if ($part==='' || $part==='.' || $part==='..' || !preg_match('/^[A-Za-z0-9_.-]+$/D',$part)) {
                throw new \InvalidArgumentException('Unsafe ZIP path.');
            }
        }
    }

    private function validateAudioPath(string $path): void
    {
        $this->validatePath($path);
        if (!preg_match('#^audio/[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,8})?/custom/[A-Za-z0-9_./-]+\.(wav|gsm|ulaw|alaw|sln|sln16|sln32|g722|g729|opus)$#D',$path)) {
            throw new \InvalidArgumentException('Unsafe or unsupported audio archive path.');
        }
    }
}
