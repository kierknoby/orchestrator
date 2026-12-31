<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/ConfigurationCapture.php';
require_once __DIR__.'/CommandCompiler.php';
require_once __DIR__.'/RecordingMediaManifest.php';

/** Creates a bounded, store-only ZIP of explicitly authorised custom recording media. */
final class RecordingMediaArchive
{
    public const MAX_FILES=400;
    public const MAX_AUDIO_BYTES=268435456;
    public const MAX_FILE_BYTES=104857600;
    private const MAX_ENVELOPE_BYTES=2097152;

    /**
     * @param string[] $selectedNames Exact recording display names explicitly selected by the operator.
     * @return array{path:string,files:int,audio_bytes:int}
     */
    public function export(string $envelopeInput,string $soundsDirectory,array $selectedNames,string $outputPath,bool $authorised): array
    {
        if (!$authorised) { throw new \InvalidArgumentException('Explicit audio export authorisation is required.'); }
        if (strlen($envelopeInput)>self::MAX_ENVELOPE_BYTES || !$selectedNames || count($selectedNames)>100) {
            throw new \InvalidArgumentException('Media archive input or selection exceeds its limit.');
        }
        if (!is_string($outputPath) || $outputPath==='' || strpos($outputPath,"\0")!==false || strlen($outputPath)>4096) {
            throw new \InvalidArgumentException('A valid exclusive output path is required.');
        }
        $selection=[];
        foreach ($selectedNames as $name) {
            if (!is_string($name) || $name==='' || strlen($name)>512 || isset($selection[$name])) {
                throw new \InvalidArgumentException('Recording selection must contain unique exact display names.');
            }
            $selection[$name]=true;
        }
        $decoded=json_decode($envelopeInput,false,32,JSON_THROW_ON_ERROR);
        if (!($decoded instanceof \stdClass) || ($decoded->schema??null)!==1
            || !isset($decoded->configuration_capture,$decoded->media_manifest)) {
            throw new \InvalidArgumentException('A schema-1 capture-media envelope is required.');
        }
        $captureInput=json_encode($decoded->configuration_capture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        $capture=(new ConfigurationCapture(new CommandCompiler()))->parse($captureInput);
        if ($capture['profile']!=='recordings') { throw new \InvalidArgumentException('A recordings-profile media envelope is required.'); }
        $manifestInput=json_encode($decoded->media_manifest,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        $idCaptureInput=null;
        if (isset($decoded->recording_id_capture)) {
            $idCaptureInput=json_encode($decoded->recording_id_capture,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        }
        $manifest=(new RecordingMediaManifest())->parse($manifestInput,ConfigurationCapture::encode($capture),$idCaptureInput);
        $root=$this->trustedRoot($soundsDirectory);
        $recordings=[];
        foreach ($manifest['recordings'] as $entry) { $recordings[$entry['displayname']]=$entry['verification']; }
        if (array_diff_key($selection,$recordings)) { throw new \InvalidArgumentException('Every selected recording must exist in the validated media manifest.'); }

        $files=[]; $totalBytes=0;
        foreach (array_keys($selection) as $displayname) {
            $verification=$recordings[$displayname];
            $customCount=0;
            $includedCount=0;
            foreach ($verification['references'] as $reference) {
                if (strpos($reference['reference'],'custom/')!==0) { continue; }
                ++$customCount;
                foreach ($reference['formats'] as $format=>$variant) {
                    if ($variant['status']==='missing') { continue; }
                    if ($variant['status']!=='available') { throw new \InvalidArgumentException('Selected custom media contains an unsafe or unverifiable variant.'); }
                    if (!isset($variant['size_bytes'],$variant['sha256']) || $variant['size_bytes']>self::MAX_FILE_BYTES
                        || count($files)>=self::MAX_FILES-2) {
                        throw new \InvalidArgumentException('Selected custom media exceeds archive file limits.');
                    }
                    $archiveName='audio/'.$verification['language'].'/'.$reference['reference'].'.'.$format;
                    $this->validateArchivePath($archiveName);
                    if (isset($files[$archiveName])) { throw new \InvalidArgumentException('Selected recordings resolve to a duplicate archive path.'); }
                    $bytes=$this->readVerified($root,$verification['language'],$reference['reference'],$format,$variant['size_bytes'],$variant['sha256']);
                    $size=strlen($bytes);
                    if ($totalBytes+$size>self::MAX_AUDIO_BYTES) { throw new \InvalidArgumentException('Selected custom media exceeds the aggregate archive size limit.'); }
                    $totalBytes+=$size;
                    $files[$archiveName]=['sha256'=>hash('sha256',$bytes),'size_bytes'=>$size,
                        'displayname'=>$displayname,'reference'=>$reference['reference'],'language'=>$verification['language'],'format'=>$format];
                    ++$includedCount;
                    unset($bytes);
                }
            }
            if ($customCount===0) { throw new \InvalidArgumentException('Selected recording has no custom/ audio references.'); }
            if ($includedCount===0) { throw new \InvalidArgumentException('Selected custom recording has no available verified audio variants.'); }
        }
        if (!$files || count($files)>self::MAX_FILES-2) { throw new \InvalidArgumentException('No selected custom audio variants are available to export.'); }
        ksort($files,SORT_STRING);
        $index=['schema'=>1,'archive_type'=>'orchestrator-custom-recording-media','indexed_files'=>[]];
        $envelopeBytes=$this->canonicalEnvelope($capture,$manifestInput,$idCaptureInput);
        $index['indexed_files'][]=['path'=>'capture-media.json','sha256'=>hash('sha256',$envelopeBytes),'size_bytes'=>strlen($envelopeBytes)];
        foreach ($files as $name=>$file) {
            $index['indexed_files'][]=['path'=>$name,'sha256'=>$file['sha256'],'size_bytes'=>$file['size_bytes'],
                'displayname'=>$file['displayname'],'reference'=>$file['reference'],'language'=>$file['language'],'format'=>$file['format']];
        }
        $entries=['capture-media.json'=>['bytes'=>$envelopeBytes,'sha256'=>null],
            'archive-index.json'=>['bytes'=>json_encode($index,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n",'sha256'=>null]];
        foreach ($entries as $name=>$entry) { $entries[$name]['sha256']=hash('sha256',$entry['bytes']); }
        if (count($entries)+count($files)>self::MAX_FILES) { throw new \InvalidArgumentException('Media archive contains too many files.'); }

        $directory=dirname($outputPath);
        $canonicalDirectory=realpath($directory);
        $basename=basename($outputPath);
        if ($canonicalDirectory===false || !is_dir($canonicalDirectory) || is_link($directory)
            || $basename==='' || $basename==='.' || $basename==='..' || strpos($basename,DIRECTORY_SEPARATOR)!==false) {
            throw new \InvalidArgumentException('Archive output directory must already exist and output name must be safe.');
        }
        $parentStat=@lstat($canonicalDirectory);
        if (!is_array($parentStat) || ($parentStat['mode']&0170000)!==0040000 || ($parentStat['mode']&0022)!==0) {
            throw new \InvalidArgumentException('Archive output directory must be a non-symlinked, non-world-writable directory.');
        }
        $outputPath=$canonicalDirectory.DIRECTORY_SEPARATOR.$basename;
        $stream=@fopen($outputPath,'x+b');
        if ($stream===false) { throw new \RuntimeException('Archive output must be new and exclusively creatable; existing files are never overwritten.'); }
        $complete=false;
        try {
            if (!@chmod($outputPath,0600)) { throw new \RuntimeException('Unable to secure media archive permissions.'); }
            $writer=new RecordingMediaZipWriter($stream);
            foreach ($entries as $name=>$entry) { $writer->add($name,$entry['bytes']); }
            foreach ($files as $name=>$file) {
                $bytes=$this->readVerified($root,$file['language'],$file['reference'],$file['format'],$file['size_bytes'],$file['sha256']);
                $writer->add($name,$bytes);
                unset($bytes);
            }
            $writer->finish();
            if (!fflush($stream)) { throw new \RuntimeException('Unable to finalize media archive.'); }
            $complete=true;
        } finally {
            fclose($stream);
            if (!$complete) { @unlink($outputPath); }
        }
        return ['path'=>$outputPath,'files'=>count($entries)+count($files),'audio_bytes'=>$totalBytes];
    }

    private function canonicalEnvelope(array $capture,string $manifestInput,?string $idCaptureInput=null): string
    {
        $envelope=['schema'=>1,'configuration_capture'=>$capture,'media_manifest'=>json_decode($manifestInput,true,32,JSON_THROW_ON_ERROR)];
        if ($idCaptureInput!==null) { $envelope['recording_id_capture']=json_decode($idCaptureInput,true,16,JSON_THROW_ON_ERROR); }
        $bytes=json_encode($envelope,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)."\n";
        if (strlen($bytes)>self::MAX_ENVELOPE_BYTES) { throw new \InvalidArgumentException('Validated capture-media envelope exceeds archive limits.'); }
        return $bytes;
    }

    private function trustedRoot(string $directory): string
    {
        if ($directory==='' || strpos($directory,"\0")!==false || !is_dir($directory) || is_link($directory)) {
            throw new \InvalidArgumentException('A trusted sounds directory is required.');
        }
        $root=realpath($directory);
        if ($root===false || $root!==rtrim($directory,DIRECTORY_SEPARATOR)) { throw new \InvalidArgumentException('Sounds directory must be canonical and non-symlinked.'); }
        return $root;
    }

    private function readVerified(string $root,string $language,string $reference,string $format,int $expectedSize,string $expectedHash): string
    {
        if (!preg_match('/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,8})?$/D',$language)
            || !preg_match('/^(wav|gsm|ulaw|alaw|sln|sln16|sln32|g722|g729|opus)$/D',$format)) {
            throw new \InvalidArgumentException('Unsafe media language or format.');
        }
        $parts=explode('/',$reference);
        if (count($parts)<2 || $parts[0]!=='custom') { throw new \InvalidArgumentException('Only custom/ audio references may be exported.'); }
        foreach ($parts as $part) { if ($part==='' || $part==='.' || $part==='..' || !preg_match('/^[A-Za-z0-9_-]+$/D',$part)) { throw new \InvalidArgumentException('Unsafe custom media reference.'); } }
        $path=$root.DIRECTORY_SEPARATOR.$language.DIRECTORY_SEPARATOR.$reference.'.'.$format;
        $current=$root;
        $directories=array_merge([$language],array_slice($parts,0,-1));
        foreach ($directories as $part) {
            $current.=DIRECTORY_SEPARATOR.$part;
            $stat=@lstat($current);
            if (!is_array($stat) || ($stat['mode']&0170000)===0120000) { throw new \InvalidArgumentException('Selected custom media is missing or unsafe.'); }
            if (($stat['mode']&0170000)!==0040000) { throw new \InvalidArgumentException('Selected custom media path contains an unsafe filesystem entry.'); }
        }
        $current.=DIRECTORY_SEPARATOR.$parts[count($parts)-1].'.'.$format;
        $fileStat=@lstat($current);
        if (!is_array($fileStat) || ($fileStat['mode']&0170000)===0120000 || ($fileStat['mode']&0170000)!==0100000) {
            throw new \InvalidArgumentException('Selected custom media path contains an unsafe filesystem entry.');
        }
        $resolved=realpath($path); $before=@lstat($path);
        if ($resolved===false || strpos($resolved,$root.DIRECTORY_SEPARATOR)!==0 || !is_array($before)
            || (($before['mode']&0170000)!==0100000) || (int)$before['size']!==$expectedSize
            || $expectedSize<0 || $expectedSize>self::MAX_FILE_BYTES || !preg_match('/^[a-f0-9]{64}$/D',$expectedHash)) {
            throw new \InvalidArgumentException('Selected custom media is changed, unsafe, or oversized.');
        }
        $handle=@fopen($path,'rb');
        if ($handle===false) { throw new \RuntimeException('Selected custom media cannot be read.'); }
        try {
            $opened=fstat($handle); $afterOpen=@lstat($path); $afterReal=realpath($path);
            if (!is_array($opened) || !is_array($afterOpen) || $opened['dev']!==$before['dev'] || $opened['ino']!==$before['ino']
                || $afterOpen['dev']!==$before['dev'] || $afterOpen['ino']!==$before['ino']
                || $afterReal===false || strpos($afterReal,$root.DIRECTORY_SEPARATOR)!==0) {
                throw new \InvalidArgumentException('Selected custom media changed during export.');
            }
            $bytes=stream_get_contents($handle,self::MAX_FILE_BYTES+1);
            $after=fstat($handle);
            if (!is_string($bytes) || strlen($bytes)!==$expectedSize || strlen($bytes)>self::MAX_FILE_BYTES
                || !is_array($after) || $after['dev']!==$before['dev'] || $after['ino']!==$before['ino']
                || !hash_equals($expectedHash,hash('sha256',$bytes))) {
                throw new \InvalidArgumentException('Selected custom media checksum or size changed since capture.');
            }
            return $bytes;
        } finally { fclose($handle); }
    }

    private function validateArchivePath(string $path): void
    {
        if (strlen($path)>1024 || strpos($path,"\\")!==false || strpos($path,"\0")!==false || $path[0]==='/') {
            throw new \InvalidArgumentException('Unsafe archive path.');
        }
        foreach (explode('/',$path) as $part) { if ($part==='' || $part==='.' || $part==='..' || !preg_match('/^[A-Za-z0-9_.-]+$/D',$part)) { throw new \InvalidArgumentException('Unsafe archive path.'); } }
    }
}

/** Minimal ZIP32 writer (STORE method) to avoid optional runtime extension dependencies. */
final class RecordingMediaZipWriter
{
    private $stream;
    private $central=[];
    private $offset=0;
    public function __construct($stream) { $this->stream=$stream; }
    public function add(string $name,string $bytes): void
    {
        $length=strlen($bytes); $nameLength=strlen($name);
        if ($length>0xffffffff || $nameLength>65535 || count($this->central)>=RecordingMediaArchive::MAX_FILES) {
            throw new \InvalidArgumentException('ZIP entry exceeds supported limits.');
        }
        $crc=(int)sprintf('%u',crc32($bytes));
        $local=pack('VvvvvvVVVvv',0x04034b50,20,0x0800,0,0,0,$crc,$length,$length,$nameLength,0).$name;
        $this->write($local); $this->write($bytes);
        $this->central[]=['name'=>$name,'crc'=>$crc,'length'=>$length,'offset'=>$this->offset-strlen($local)-$length];
    }
    public function finish(): void
    {
        $start=$this->offset;
        foreach ($this->central as $entry) {
            $name=$entry['name']; $length=$entry['length'];
            $central=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0x0800,0,0,0,$entry['crc'],$length,$length,strlen($name),0,0,0,0,0,$entry['offset']).$name;
            $this->write($central);
        }
        $size=$this->offset-$start; $count=count($this->central);
        if ($count>65535 || $start>0xffffffff || $size>0xffffffff) { throw new \InvalidArgumentException('ZIP archive exceeds ZIP32 limits.'); }
        $this->write(pack('VvvvvVVv',0x06054b50,0,0,$count,$count,$size,$start,0));
    }
    private function write(string $bytes): void
    {
        $length=strlen($bytes); $written=0;
        while ($written<$length) {
            $count=fwrite($this->stream,substr($bytes,$written));
            if (!is_int($count) || $count<1) { throw new \RuntimeException('Unable to write media archive.'); }
            $written+=$count;
        }
        $this->offset+=$length;
    }
}
