<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

/** Read-only verifier for explicitly configured Asterisk sound trees. */
final class RecordingMediaVerifier
{
    public const MAX_REFERENCES=100;
    public const MAX_FORMATS=5;
    public const MAX_FILE_CHECKS=400;
    public const MAX_FILE_BYTES=104857600;
    public const MAX_TOTAL_BYTES=536870912;
    private const FORMATS=['wav','gsm','ulaw','alaw','sln','sln16','sln32','g722','g729','opus'];
    private const MAX_LANGUAGES=20;

    private $soundsDirectory;
    private $languages;
    private $formats;
    private $maxFileBytes;
    private $maxTotalBytes;

    public function __construct(string $soundsDirectory,array $languages,array $formats,int $maxFileBytes=self::MAX_FILE_BYTES,int $maxTotalBytes=self::MAX_TOTAL_BYTES)
    {
        if (!$soundsDirectory || strpos($soundsDirectory,"\0")!==false || !is_dir($soundsDirectory) || is_link($soundsDirectory)) {
            throw new \InvalidArgumentException('A trusted, existing sounds directory is required.');
        }
        $canonicalDirectory=realpath($soundsDirectory);
        if ($canonicalDirectory===false || $canonicalDirectory!==rtrim($soundsDirectory,DIRECTORY_SEPARATOR)) {
            throw new \InvalidArgumentException('The sounds directory must be supplied as a canonical path without symlinks.');
        }
        if (!$languages || count($languages)>self::MAX_LANGUAGES) {
            throw new \InvalidArgumentException('Invalid bounded language allowlist.');
        }
        $seenLanguages=[];
        foreach ($languages as $language) {
            if (!is_string($language) || !preg_match('/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,8})?$/D',$language)
                || isset($seenLanguages[$language])) {
                throw new \InvalidArgumentException('Invalid bounded language allowlist.');
            }
            $seenLanguages[$language]=true;
        }
        if (!$formats || count($formats)>self::MAX_FORMATS) {
            throw new \InvalidArgumentException('Invalid bounded format allowlist.');
        }
        $seenFormats=[];
        foreach ($formats as $format) {
            if (!is_string($format) || !in_array($format,self::FORMATS,true) || isset($seenFormats[$format])) {
                throw new \InvalidArgumentException('Invalid bounded format allowlist.');
            }
            $seenFormats[$format]=true;
        }
        if ($maxFileBytes<1 || $maxFileBytes>self::MAX_FILE_BYTES || $maxTotalBytes<1 || $maxTotalBytes>self::MAX_TOTAL_BYTES) {
            throw new \InvalidArgumentException('Invalid verifier size bounds.');
        }
        $this->soundsDirectory=$canonicalDirectory;
        $this->languages=array_fill_keys($languages,true);
        $this->formats=$formats;
        $this->maxFileBytes=$maxFileBytes;
        $this->maxTotalBytes=$maxTotalBytes;
    }

    /** Each ampersand-separated extensionless reference is checked in its original order. */
    public function verify(string $references,string $language): array
    {
        if (!isset($this->languages[$language])) { throw new \InvalidArgumentException('Language is not allowlisted.'); }
        $items=explode('&',$references);
        if (!$references || count($items)>self::MAX_REFERENCES
            || count($items)*count($this->formats)>self::MAX_FILE_CHECKS) {
            throw new \InvalidArgumentException('Invalid or excessive recording references.');
        }
        $root=realpath($this->soundsDirectory);
        if ($root===false || !is_dir($root)) { throw new \RuntimeException('Trusted sounds directory is unavailable.'); }
        $totalBytes=0;
        $results=[];
        foreach ($items as $index=>$reference) {
            if (!$this->validReference($reference)) {
                $results[]=['reference_index'=>$index,'status'=>'unsafe','reason'=>'invalid_reference'];
                continue;
            }
            $formats=[];
            foreach ($this->formats as $format) {
                $formats[$format]=$this->inspect($root,$language,$reference,$format,$totalBytes);
            }
            $statuses=array_column($formats,'status');
            $status=in_array('unsafe',$statuses,true)?'unsafe':(in_array('unreadable',$statuses,true)?'unreadable':(in_array('available',$statuses,true)?'available':'missing'));
            $results[]=['reference'=>$reference,'status'=>$status,'formats'=>$formats];
        }
        return ['language'=>$language,'references'=>$results,'candidate_file_count'=>count($items)*count($this->formats),'hashed_bytes'=>$totalBytes];
    }

    private function validReference(string $reference): bool
    {
        if ($reference==='' || strpos($reference,"\0")!==false || strpos($reference,'\\')!==false
            || $reference[0]==='/' || strpos($reference,':')!==false || strpos($reference,'.')!==false) { return false; }
        foreach (explode('/',$reference) as $segment) {
            if ($segment==='' || $segment==='.' || $segment==='..' || !preg_match('/^[A-Za-z0-9_-]+$/D',$segment)) { return false; }
        }
        return true;
    }

    private function inspect(string $root,string $language,string $reference,string $format,int &$totalBytes): array
    {
        $relative=$language.'/'.$reference.'.'.$format;
        $parts=explode('/',$relative);
        $current=$root;
        $last=count($parts)-1;
        foreach ($parts as $index=>$part) {
            $current.=DIRECTORY_SEPARATOR.$part;
            $stat=@lstat($current);
            if ($stat===false) {
                $parent=@lstat(dirname($current));
                if (is_array($parent) && (($parent['mode']&0170000)===0040000)
                    && (($parent['mode']&0444)===0 || ($parent['mode']&0111)===0)) {
                    return ['status'=>'unreadable'];
                }
                return ['status'=>'missing'];
            }
            $type=$stat['mode']&0170000;
            if ($type===0120000) { return ['status'=>'unsafe','reason'=>'symbolic_link']; }
            if ($index<$last && $type!==0040000) { return ['status'=>'unsafe','reason'=>'non_directory_component']; }
            if ($index===$last && $type!==0100000) { return ['status'=>'unsafe','reason'=>'non_regular_file']; }
            if ($index<$last && ($stat['mode']&0111)===0) { return ['status'=>'unreadable']; }
        }
        $resolved=realpath($current);
        if ($resolved===false || strpos($resolved,$root.DIRECTORY_SEPARATOR)!==0) { return ['status'=>'unsafe','reason'=>'outside_sounds_directory']; }
        $expected=@lstat($current);
        if (!is_array($expected) || (($expected['mode']&0170000)!==0100000)) { return ['status'=>'unsafe','reason'=>'non_regular_file']; }
        if (($expected['mode']&0444)===0) { return ['status'=>'unreadable']; }
        if (!is_readable($current)) { return ['status'=>'unreadable']; }
        $size=(int)$expected['size'];
        if ($size<0 || $size>$this->maxFileBytes || $totalBytes+$size>$this->maxTotalBytes) {
            return ['status'=>'unsafe','reason'=>'size_limit_exceeded','size_bytes'=>$size];
        }
        $stream=@fopen($current,'rb');
        if ($stream===false) { return ['status'=>'unreadable']; }
        $opened=fstat($stream);
        $pathAfterOpen=@lstat($current);
        $resolvedAfterOpen=realpath($current);
        if (!is_array($opened) || (($opened['mode']&0170000)!==0100000)
            || $opened['dev']!==$expected['dev'] || $opened['ino']!==$expected['ino']
            || !is_array($pathAfterOpen) || (($pathAfterOpen['mode']&0170000)!==0100000)
            || $pathAfterOpen['dev']!==$expected['dev'] || $pathAfterOpen['ino']!==$expected['ino']
            || $resolvedAfterOpen===false || strpos($resolvedAfterOpen,$root.DIRECTORY_SEPARATOR)!==0) {
            fclose($stream);
            return ['status'=>'unsafe','reason'=>'file_changed_during_check'];
        }
        $hash=hash_init('sha256');
        $read=0;
        while (!feof($stream)) {
            $chunk=fread($stream,65536);
            if ($chunk===false) { fclose($stream); return ['status'=>'unreadable']; }
            if ($chunk==='') { break; }
            $read+=strlen($chunk);
            if ($read>$this->maxFileBytes || $totalBytes+$read>$this->maxTotalBytes) {
                fclose($stream);
                return ['status'=>'unsafe','reason'=>'size_limit_exceeded'];
            }
            hash_update($hash,$chunk);
        }
        $after=fstat($stream);
        fclose($stream);
        if (!is_array($after) || $read!==(int)$after['size'] || $after['dev']!==$expected['dev'] || $after['ino']!==$expected['ino']) {
            return ['status'=>'unsafe','reason'=>'file_changed_during_check'];
        }
        $totalBytes+=$read;
        return ['status'=>'available','size_bytes'=>$read,'sha256'=>hash_final($hash)];
    }
}
