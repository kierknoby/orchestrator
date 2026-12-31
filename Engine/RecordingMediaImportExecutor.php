<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/RecordingMediaImportPlanner.php';

/** Executes an explicitly approved sealed media plan with create-exclusive writes only. */
final class RecordingMediaImportExecutor
{
    private $afterWriteChunk;

    /** Optional chunk hook exists for deterministic interrupted-write contracts; production callers omit it. */
    public function __construct(?callable $afterWriteChunk=null)
    {
        $this->afterWriteChunk=$afterWriteChunk;
    }

    public function execute(string $archivePath,string $soundsDirectory,string $currentTargetCapture,array $plan,string $approvedPlanHash): array
    {
        if (!PlanManifest::verify($plan) || !is_string($approvedPlanHash)
            || !preg_match('/^[a-f0-9]{64}$/D',$approvedPlanHash)
            || !hash_equals($plan['plan_sha256'],$approvedPlanHash)
            || ($plan['kind']??null)!=='create_only_recording_media_import' || ($plan['status']??null)!=='review_only'
            || ($plan['execution_enabled']??true)!==false || ($plan['commands']??null)!==[]
            || !is_array($plan['files']??null) || !is_array($plan['operations']??null)) {
            throw new \InvalidArgumentException('A valid sealed create-only plan with explicit matching hash approval is required.');
        }
        if (($plan['conflicting_files']??[]) || ($plan['unverifiable_files']??[])) {
            throw new \InvalidArgumentException('Conflicting or unverifiable destinations prevent media import.');
        }
        $capture=(new ConfigurationCapture(new CommandCompiler()))->parse($currentTargetCapture);
        $precondition=$plan['target_precondition']??[];
        $plannedCaptureTime=is_string($precondition['captured_at']??null)?strtotime($precondition['captured_at']):false;
        $currentCaptureTime=strtotime($capture['captured_at']);
        if ($capture['profile']!=='recordings' || ($plan['target_identity']??null)!==$capture['source']
            || ($precondition['source']??null)!==$capture['source'] || ($precondition['profile']??null)!=='recordings'
            || $plannedCaptureTime===false || $currentCaptureTime===false || $currentCaptureTime<$plannedCaptureTime
            || ($precondition['recordings_sha256']??null)!==$capture['hashes']['recordings']
            || ($precondition['hashes']??null)!==$capture['hashes']) {
            throw new \InvalidArgumentException('Target identity or recordings configuration changed since plan creation.');
        }
        foreach (['source','profile','captured_at','recordings_sha256','hashes'] as $required) {
            if (!array_key_exists($required,$precondition)) { throw new \InvalidArgumentException('Target precondition is incomplete.'); }
        }
        $root=$this->trustedRoot($soundsDirectory);
        if (($plan['trusted_destination']['root']??null)!==$root) { throw new \InvalidArgumentException('Trusted destination differs from the approved plan.'); }
        if (($plan['trusted_destination']['policy']??null)!=='create-only; no overwrite; no execution') {
            throw new \InvalidArgumentException('Approved destination policy is not create-only.');
        }
        $inspector=new RecordingMediaArchiveInspector();
        $inspection=$inspector->inspect($archivePath);
        $archive=$plan['archive']??[];
        foreach (['sha256','files','audio_bytes','embedded_configuration_capture_sha256','embedded_media_manifest_sha256'] as $required) {
            if (!array_key_exists($required,$archive)) { throw new \InvalidArgumentException('Approved archive binding is incomplete.'); }
        }
        if (($archive['sha256']??null)!==$inspection['archive_sha256'] || ($archive['files']??null)!==$inspection['files']
            || ($archive['audio_bytes']??null)!==$inspection['audio_bytes']
            || ($archive['embedded_configuration_capture_sha256']??null)!==hash('sha256',ConfigurationCapture::encode($inspection['configuration_capture']))
            || ($archive['embedded_media_manifest_sha256']??null)!==hash('sha256',ConfigurationCapture::encode($inspection['media_manifest']))) {
            throw new \InvalidArgumentException('Archive integrity or embedded metadata changed since plan creation.');
        }
        $inventory=[];
        foreach ($inspection['inventory'] as $entry) { if ($entry['type']==='audio') { $inventory[$entry['path']]=$entry; } }
        if (count($plan['files'])!==count($inventory)) { throw new \InvalidArgumentException('Approved plan audio inventory is incomplete.'); }
        $checked=[]; $planPaths=[]; $expectedOperations=[]; $providedOperations=[];
        foreach ($plan['operations'] as $operation) {
            if (!is_array($operation) || ($operation['operation']??null)!=='create'
                || ($operation['replace_existing']??true)!==false || !is_string($operation['path']??null)
                || isset($providedOperations[$operation['path']])) {
                throw new \InvalidArgumentException('Malformed or duplicate create-only operation.');
            }
            $providedOperations[$operation['path']]=$operation;
        }
        foreach ($plan['files'] as $file) {
            if (!is_array($file) || !is_string($file['archive_path']??null) || !isset($inventory[$file['archive_path']])) {
                throw new \InvalidArgumentException('Approved plan contains an unknown audio path.');
            }
            if (isset($planPaths[$file['archive_path']])) { throw new \InvalidArgumentException('Approved plan contains duplicate audio paths.'); }
            $planPaths[$file['archive_path']]=true;
            $entry=$inventory[$file['archive_path']];
            foreach (['archive_sha256','archive_size_bytes','destination','classification','target_status'] as $required) {
                if (!array_key_exists($required,$file)) { throw new \InvalidArgumentException('Approved file state is incomplete.'); }
            }
            if (($file['archive_sha256']??null)!==$entry['sha256'] || ($file['archive_size_bytes']??null)!==$entry['size_bytes']) {
                throw new \InvalidArgumentException('Approved audio inventory differs from the validated archive.');
            }
            $expectedDestination=substr($file['archive_path'],strlen('audio/'));
            if (($file['destination']??null)!==$expectedDestination) {
                throw new \InvalidArgumentException('Approved destination does not match its archive path.');
            }
            $target=$this->inspectTarget($root,$file);
            $classification=$file['classification']??null;
            $idempotentCreate=$classification==='eligible_for_creation' && ($file['target_status']??null)==='missing'
                && $target['status']==='available' && $this->matches($target,$entry);
            if (!$idempotentCreate && (($file['target_status']??null)!==($target['status']??null)
                || ($file['target_sha256']??null)!==($target['sha256']??null)
                || ($file['target_size_bytes']??null)!==($target['size_bytes']??null)
                || ($file['target_reason']??null)!==($target['reason']??null))) {
                throw new \InvalidArgumentException('Target destination state differs from the sealed plan observation.');
            }
            if ($classification==='eligible_for_creation') {
                $operation=$providedOperations[$file['archive_path']]??null;
                if (!is_array($operation) || ($operation['destination']??null)!==$file['destination']
                    || ($operation['sha256']??null)!==$entry['sha256'] || ($operation['size_bytes']??null)!==$entry['size_bytes']) {
                    throw new \InvalidArgumentException('Create operation differs from approved archive inventory.');
                }
                $expectedOperations[$file['archive_path']]=true;
                if ($target['status']==='missing') {
                    // This is the only file state eligible for a new exclusive create.
                } elseif ($target['status']==='available' && $this->matches($target,$entry)) {
                    // A previous attempt may have completed this exclusive create before reporting an interruption.
                } else {
                    throw new \InvalidArgumentException('A planned destination became conflicting or unverifiable.');
                }
            } elseif ($classification==='already_matching') {
                if ($target['status']!=='available' || !$this->matches($target,$entry)) {
                    throw new \InvalidArgumentException('An already-matching destination changed since plan creation.');
                }
            } else {
                throw new \InvalidArgumentException('Only create-only eligible or already-matching files can execute.');
            }
            $checked[$file['archive_path']]=['file'=>$file,'archive_entry'=>$entry,'target'=>$target];
        }
        if (array_diff_key($planPaths,$inventory) || array_diff_key($inventory,$planPaths)
            || array_diff_key($providedOperations,$expectedOperations) || array_diff_key($expectedOperations,$providedOperations)) {
            throw new \InvalidArgumentException('Create operations do not exactly match approved eligible files.');
        }
        $results=[]; $failures=[]; $created=[]; $already=[];
        foreach ($checked as $path=>$state) {
            $file=$state['file']; $entry=$state['archive_entry']; $target=$state['target'];
            if (($file['classification']??null)==='already_matching'
                || ($target['status']==='available' && $this->matches($target,$entry))) {
                $already[]=$path; $results[]=['path'=>$path,'status'=>'already_matching']; continue;
            }
            try {
                $payload=$inspector->readVerifiedAudio($archivePath,$inspection['archive_sha256'],$entry);
                if (strlen($payload)!==$entry['size_bytes'] || !hash_equals($entry['sha256'],hash('sha256',$payload))) {
                    throw new \RuntimeException('Approved payload failed checksum verification.');
                }
                $written=$this->createExclusive($root,$file['destination'],$payload);
                if ($written==='exists') {
                    $after=$this->inspectTarget($root,$file);
                    if ($after['status']==='available' && $this->matches($after,$entry)) {
                        $already[]=$path; $results[]=['path'=>$path,'status'=>'already_matching']; continue;
                    }
                    throw new \RuntimeException('Destination appeared during import and was not overwritten.');
                }
                $after=$this->inspectTarget($root,$file);
                if ($after['status']!=='available' || !$this->matches($after,$entry)) {
                    throw new \RuntimeException('Created file failed post-write verification.');
                }
                $created[]=$path; $results[]=['path'=>$path,'status'=>'created','sha256'=>$after['sha256'],'size_bytes'=>$after['size_bytes']];
            } catch (\Throwable $error) {
                $failures[]=['path'=>$path,'reason'=>'create_or_verify_failed'];
                $results[]=['path'=>$path,'status'=>'failed','reason'=>'create_or_verify_failed'];
            }
        }
        $status=$failures?($created||$already?'partial_failure':'failed'):'completed';
        return ['status'=>$status,'execution_enabled'=>false,'approved_plan_sha256'=>$approvedPlanHash,
            'created'=>$created,'already_matching'=>$already,'failures'=>$failures,'files'=>$results,
            'completed_count'=>count($created)+count($already),'failed_count'=>count($failures),
            'database_modified'=>false,'freepbx_reloaded'=>false];
    }

    private function trustedRoot(string $directory): string
    {
        $root=realpath($directory);
        if ($root===false || !is_dir($root) || is_link($directory) || $root!==rtrim($directory,DIRECTORY_SEPARATOR)) {
            throw new \InvalidArgumentException('A canonical trusted local sounds directory is required.');
        }
        $stat=@lstat($root);
        if (!is_array($stat) || ($stat['mode']&0170000)!==0040000 || ($stat['mode']&0022)!==0) {
            throw new \InvalidArgumentException('Trusted sounds directory must not be group/world writable.');
        }
        return $root;
    }

    private function inspectTarget(string $root,array $file): array
    {
        $destination=$file['destination']??null;
        if (!is_string($destination) || strpos($destination,"\\")!==false || strpos($destination,"\0")!==false
            || $destination==='' || $destination[0]==='/') { throw new \InvalidArgumentException('Unsafe approved destination path.'); }
        $parts=explode('/',$destination); $filename=array_pop($parts); $dot=strrpos($filename,'.');
        if ($dot===false) { throw new \InvalidArgumentException('Unsupported approved destination path.'); }
        $basename=substr($filename,0,$dot); $format=substr($filename,$dot+1);
        if (!$parts || !preg_match('/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,8})?$/D',$parts[0])
            || !preg_match('/^(wav|gsm|ulaw|alaw|sln|sln16|sln32|g722|g729|opus)$/D',$format)
            || !preg_match('/^[A-Za-z0-9_-]+$/D',$basename)) {
            throw new \InvalidArgumentException('Unsupported approved destination path.');
        }
        $reference=implode('/',array_merge(array_slice($parts,1),[$basename]));
        $this->assertParents($root,$parts);
        $verifier=new RecordingMediaVerifier($root,[$parts[0]],[$format],RecordingMediaVerifier::MAX_FILE_BYTES,
            RecordingMediaVerifier::MAX_FILE_BYTES);
        $result=$verifier->verify($reference,$parts[0]);
        return $result['references'][0]['formats'][$format]??['status'=>'unsafe'];
    }

    private function assertParents(string $root,array $directories): void
    {
        $current=$root;
        foreach ($directories as $index=>$part) {
            if ($part==='' || $part==='.' || $part==='..' || !preg_match('/^[A-Za-z0-9_-]+$/D',$part)) {
                throw new \InvalidArgumentException('Unsafe destination path component.');
            }
            $current.=DIRECTORY_SEPARATOR.$part; $stat=@lstat($current);
            if (!is_array($stat) && $index===0) { throw new \InvalidArgumentException('Destination language directory must already exist.'); }
            if (is_array($stat) && (($stat['mode']&0170000)!==0040000)) {
                throw new \InvalidArgumentException('Destination contains a symlink or non-directory component.');
            }
            if (is_array($stat) && (($stat['mode']&0022)!==0)) {
                throw new \InvalidArgumentException('Destination directory is group/world writable.');
            }
        }
    }

    private function matches(array $state,array $entry): bool
    {
        return ($state['status']??null)==='available' && ($state['size_bytes']??null)===$entry['size_bytes']
            && is_string($state['sha256']??null) && hash_equals($entry['sha256'],$state['sha256']);
    }

    private function createExclusive(string $root,string $destination,string $payload): string
    {
        $parts=explode('/',$destination); $filename=array_pop($parts); $directory=$root;
        $language=array_shift($parts);
        if (!is_string($language) || !preg_match('/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,8})?$/D',$language)) {
            throw new \RuntimeException('Destination language is unsafe.');
        }
        $directory.=DIRECTORY_SEPARATOR.$language;
        $languageStat=@lstat($directory);
        if (!is_array($languageStat) || ($languageStat['mode']&0170000)!==0040000 || ($languageStat['mode']&0022)!==0
            || realpath($directory)===false || strpos(realpath($directory),$root.DIRECTORY_SEPARATOR)!==0) {
            throw new \RuntimeException('Destination language directory must exist and be safe.');
        }
        $directoryMode=$languageStat['mode']&0777;
        foreach ($parts as $part) {
            $directory.=DIRECTORY_SEPARATOR.$part; $stat=@lstat($directory);
            if (!is_array($stat)) {
                $oldUmask=umask(0077);
                try { $created=@mkdir($directory,$directoryMode); }
                finally { umask($oldUmask); }
                if (!$created) {
                    $stat=@lstat($directory);
                    if (!is_array($stat)) { throw new \RuntimeException('Unable to create destination directory.'); }
                }
                $stat=@lstat($directory);
                if ($created) {
                    $resolvedCreated=realpath($directory);
                    if (!is_array($stat) || ($stat['mode']&0170000)!==0040000
                        || $resolvedCreated===false || strpos($resolvedCreated,$root.DIRECTORY_SEPARATOR.$language.DIRECTORY_SEPARATOR)!==0
                            || !$this->setCreatedMetadata($directory,$stat,$this->parentStat(dirname($directory)),$directoryMode)) {
                        throw new \RuntimeException('Unable to secure newly created custom directory.');
                    }
                    $stat=@lstat($directory);
                }
            }
            if (!is_array($stat) || ($stat['mode']&0170000)!==0040000 || ($stat['mode']&0022)!==0) {
                throw new \RuntimeException('Destination directory changed or is unsafe.');
            }
            $resolved=realpath($directory);
            if ($resolved===false || strpos($resolved,$root.DIRECTORY_SEPARATOR)!==0 || strpos($resolved,$root.DIRECTORY_SEPARATOR.$language.DIRECTORY_SEPARATOR)!==0) {
                throw new \RuntimeException('Destination escaped trusted sounds directory.');
            }
        }
        $path=$directory.DIRECTORY_SEPARATOR.$filename;
        $parentStat=@lstat($directory);
        if (!is_array($parentStat) || ($parentStat['mode']&0170000)!==0040000) {
            throw new \RuntimeException('Destination parent changed before file creation.');
        }
        $oldUmask=umask(0077);
        try { $stream=@fopen($path,'x+b'); }
        finally { umask($oldUmask); }
        if ($stream===false) { return 'exists'; }
        $identity=fstat($stream); $complete=false;
        try {
            $pathIdentity=@lstat($path);
            if (!is_array($identity) || !is_array($pathIdentity) || $pathIdentity['dev']!==$identity['dev']
                || $pathIdentity['ino']!==$identity['ino'] || ($pathIdentity['mode']&0170000)!==0100000
                || ($pathIdentity['mode']&0077)!==0) {
                throw new \RuntimeException('New destination file identity or permissions are unsafe.');
            }
            if (!$this->setCreatedMetadata($path,$identity,$parentStat,0600)) {
                throw new \RuntimeException('Unable to apply trusted parent ownership and private file permissions.');
            }
            $offset=0; $length=strlen($payload);
            while ($offset<$length) {
                $chunk=substr($payload,$offset,min(65536,$length-$offset)); $written=0;
                while ($written<strlen($chunk)) {
                    $count=fwrite($stream,substr($chunk,$written));
                    if (!is_int($count) || $count<1) { throw new \RuntimeException('Destination write interrupted.'); }
                    $written+=$count;
                }
                $offset+=strlen($chunk);
                if ($this->afterWriteChunk!==null) { call_user_func($this->afterWriteChunk,$offset,$length); }
            }
            if (!fflush($stream) || (function_exists('fsync') && !fsync($stream))) { throw new \RuntimeException('Destination flush failed.'); }
            $complete=true;
        } finally {
            fclose($stream);
            if (!$complete && is_array($identity)) {
                $current=@lstat($path);
                if (is_array($current) && $current['dev']===$identity['dev'] && $current['ino']===$identity['ino']) { @unlink($path); }
            }
        }
        return 'created';
    }

    private function parentStat(string $path): array
    {
        $stat=@lstat($path);
        if (!is_array($stat) || ($stat['mode']&0170000)!==0040000) {
            throw new \RuntimeException('Trusted destination parent changed.');
        }
        return $stat;
    }

    /** Apply metadata only after proving the path still names this newly created inode. */
    private function setCreatedMetadata(string $path,array $identity,array $parent,int $mode): bool
    {
        $current=@lstat($path);
        if (!is_array($current) || $current['dev']!==$identity['dev'] || $current['ino']!==$identity['ino']) { return false; }
        if ($current['uid']!==$parent['uid'] && !@chown($path,$parent['uid'])) { return false; }
        $current=@lstat($path);
        if (!is_array($current) || $current['dev']!==$identity['dev'] || $current['ino']!==$identity['ino']) { return false; }
        if ($current['gid']!==$parent['gid'] && !@chgrp($path,$parent['gid'])) { return false; }
        $current=@lstat($path);
        if (!is_array($current) || $current['dev']!==$identity['dev'] || $current['ino']!==$identity['ino']) { return false; }
        if (!@chmod($path,$mode)) { return false; }
        $current=@lstat($path);
        return is_array($current) && $current['dev']===$identity['dev'] && $current['ino']===$identity['ino']
            && $current['uid']===$parent['uid'] && $current['gid']===$parent['gid']
            && ($current['mode']&0777)===$mode;
    }
}
