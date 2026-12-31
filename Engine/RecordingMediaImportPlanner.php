<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/ConfigurationCapture.php';
require_once __DIR__.'/CommandCompiler.php';
require_once __DIR__.'/RecordingMediaArchiveInspector.php';
require_once __DIR__.'/RecordingMediaVerifier.php';
require_once __DIR__.'/PlanManifest.php';

/** Builds a sealed, create-only media import review plan. It never writes media. */
final class RecordingMediaImportPlanner
{
    public function plan(string $archivePath,string $soundsDirectory,string $targetCaptureInput): array
    {
        $inspection=(new RecordingMediaArchiveInspector())->inspect($archivePath);
        $capture=(new ConfigurationCapture(new CommandCompiler()))->parse($targetCaptureInput);
        if ($capture['profile']!=='recordings') { throw new \InvalidArgumentException('A fresh recordings-profile target capture is required.'); }
        $root=realpath($soundsDirectory);
        if ($root===false || !is_dir($root) || is_link($soundsDirectory) || $root!==rtrim($soundsDirectory,DIRECTORY_SEPARATOR)) {
            throw new \InvalidArgumentException('A canonical trusted local sounds directory is required.');
        }
        $rootStat=@lstat($root);
        if (!is_array($rootStat) || ($rootStat['mode']&0170000)!==0040000 || ($rootStat['mode']&0022)!==0) {
            throw new \InvalidArgumentException('Trusted sounds directory must not be group/world writable.');
        }
        $files=[]; $operations=[]; $destinationKeys=[]; $destinationNames=[]; $rootStat=@lstat($root);
        foreach ($inspection['inventory'] as $entry) {
            if ($entry['type']!=='audio') { continue; }
            if ($entry['size_bytes']<1) { throw new \InvalidArgumentException('Empty archived media cannot be imported.'); }
            $relative=substr($entry['path'],strlen('audio/'));
            $slash=strpos($relative,'/');
            if ($slash===false) { throw new \InvalidArgumentException('Archive audio dependency path is malformed.'); }
            $language=substr($relative,0,$slash);
            $filename=substr($relative,$slash+1);
            $dot=strrpos($filename,'.');
            if ($dot===false) { throw new \InvalidArgumentException('Archive audio dependency has no supported format.'); }
            $reference=substr($filename,0,$dot); $format=substr($filename,$dot+1);
            $destination=$language.'/'.$reference.'.'.$format;
            $key=strtolower($destination);
            if (isset($destinationKeys[$key]) || isset($destinationNames[$destination])) {
                throw new \InvalidArgumentException('Archive contains ambiguous destination paths.');
            }
            $destinationKeys[$key]=true;
            $destinationNames[$destination]=true;
            $this->validateDestinationParents($root,$language,substr($reference,0,strrpos($reference,'/')===false?$reference:strrpos($reference,'/')));
            $verifier=new RecordingMediaVerifier($root,[$language],[$format],RecordingMediaVerifier::MAX_FILE_BYTES,
                RecordingMediaVerifier::MAX_FILE_BYTES);
            $checked=$verifier->verify($reference,$language);
            $variant=$checked['references'][0]['formats'][$format]??null;
            if (!is_array($variant)) { throw new \InvalidArgumentException('Archive media dependency could not be verified.'); }
            if ($variant['status']==='missing') {
                $status='eligible_for_creation';
                $operation=['operation'=>'create','path'=>$entry['path'],'destination'=>$destination,
                    'sha256'=>$entry['sha256'],'size_bytes'=>$entry['size_bytes'],'replace_existing'=>false];
                $operations[]=$operation;
            } elseif ($variant['status']==='available' && $variant['size_bytes']===$entry['size_bytes']
                && hash_equals($entry['sha256'],$variant['sha256'])) {
                $status='already_matching';
            } elseif ($variant['status']==='available') {
                $status='conflicting';
            } else {
                $status='unverifiable';
            }
            $files[]=['archive_path'=>$entry['path'],'destination'=>$destination,'displayname'=>$entry['displayname'],
                'reference'=>$entry['reference'],'language'=>$language,'format'=>$format,'archive_sha256'=>$entry['sha256'],
                'archive_size_bytes'=>$entry['size_bytes'],'target_status'=>$variant['status'],
                'target_sha256'=>$variant['sha256']??null,'target_size_bytes'=>$variant['size_bytes']??null,
                'target_reason'=>$variant['reason']??null,'classification'=>$status];
        }
        $plan=['kind'=>'create_only_recording_media_import','status'=>'review_only','execution_enabled'=>false,
            'archive'=>['sha256'=>$inspection['archive_sha256'],'files'=>$inspection['files'],'audio_bytes'=>$inspection['audio_bytes'],
                'embedded_configuration_capture_sha256'=>hash('sha256',ConfigurationCapture::encode($inspection['configuration_capture'])),
                'embedded_media_manifest_sha256'=>hash('sha256',ConfigurationCapture::encode($inspection['media_manifest']))],
            'target_identity'=>$capture['source'],
            'target_precondition'=>['source'=>$capture['source'],'profile'=>$capture['profile'],'captured_at'=>$capture['captured_at'],
                'hashes'=>$capture['hashes'],'recordings_sha256'=>$capture['hashes']['recordings']],
            'trusted_destination'=>['root'=>$root,'policy'=>'create-only; no overwrite; no execution'],
            'files'=>$files,'operations'=>$operations,'conflicting_files'=>array_values(array_map(static function($file){
                return $file['archive_path'];
            },array_filter($files,static function($file){return $file['classification']==='conflicting';}))),
            'unverifiable_files'=>array_values(array_map(static function($file){
                return $file['archive_path'];
            },array_filter($files,static function($file){return $file['classification']==='unverifiable';}))),
            'commands'=>[],'reason'=>'Review-only create plan. Existing conflicts are never overwritten; execution is disabled.'];
        $sealed=PlanManifest::seal($plan);
        if (strlen(ConfigurationCapture::encode($sealed))>2097152) { throw new \InvalidArgumentException('Media import plan exceeds its size limit.'); }
        return $sealed;
    }

    private function validateDestinationParents(string $root,string $language,string $referenceDirectory): void
    {
        $parts=array_merge([$language],explode('/',$referenceDirectory));
        $current=$root;
        foreach ($parts as $index=>$part) {
            if ($part==='' || $part==='.' || $part==='..' || !preg_match('/^[A-Za-z0-9_-]+$/D',$part)) {
                throw new \InvalidArgumentException('Unsafe archive destination dependency.');
            }
            $current.=DIRECTORY_SEPARATOR.$part;
            $stat=@lstat($current);
            if (!is_array($stat)) {
                if ($index===0) { throw new \InvalidArgumentException('Archive language directory must already exist.'); }
                continue;
            }
            if (($stat['mode']&0170000)===0120000 || ($stat['mode']&0170000)!==0040000) {
                throw new \InvalidArgumentException('Archive destination has an unsafe path component.');
            }
            if (($stat['mode']&0022)!==0) { throw new \InvalidArgumentException('Archive destination directory is group/world writable.'); }
        }
    }
}
