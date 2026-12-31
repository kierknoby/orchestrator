<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

/** Private per-session staging for bounded workbench ZIP uploads and downloads. */
final class WorkbenchMediaArchiveStore
{
    public const MAX_ARCHIVE_BYTES=285212672;
    private const CHUNK_BYTES=65536;

    public function directory(string $workspaceId): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D',$workspaceId)) { throw new \InvalidArgumentException('Invalid private media workspace.'); }
        $effectiveUid=function_exists('posix_geteuid')?posix_geteuid():getmyuid();
        $base=rtrim(sys_get_temp_dir(),DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'orchestrator-workbench-'.$effectiveUid;
        if (!file_exists($base)) {
            if (!@mkdir($base,0700) && !is_dir($base)) { throw new \RuntimeException('Private media staging is unavailable.'); }
            @chmod($base,0700);
        }
        $baseStat=@lstat($base);
        if (!is_array($baseStat) || ($baseStat['mode']&0170000)!==0040000 || ($baseStat['mode']&0077)!==0
            || is_link($base) || (function_exists('posix_geteuid') && fileowner($base)!==posix_geteuid())) {
            throw new \RuntimeException('Private media staging is unsafe.');
        }
        $this->pruneExpiredWorkspaces($base,$workspaceId);
        $directory=$base.DIRECTORY_SEPARATOR.$workspaceId;
        if (!file_exists($directory)) {
            if (!@mkdir($directory,0700) && !is_dir($directory)) { throw new \RuntimeException('Private media workspace is unavailable.'); }
            @chmod($directory,0700);
        }
        $stat=@lstat($directory);
        if (!is_array($stat) || ($stat['mode']&0170000)!==0040000 || ($stat['mode']&0077)!==0 || is_link($directory)
            || (function_exists('posix_geteuid') && fileowner($directory)!==posix_geteuid())) {
            throw new \RuntimeException('Private media workspace is unsafe.');
        }
        $this->pruneWorkspaceArchives($directory);
        return $directory;
    }

    /** Store only a PHP-validated upload; arbitrary local paths are never accepted. */
    public function storeUpload(string $temporaryPath,int $uploadError,int $reportedSize,string $directory): string
    {
        if (!is_uploaded_file($temporaryPath) || $uploadError!==UPLOAD_ERR_OK || $reportedSize<1
            || $reportedSize>self::MAX_ARCHIVE_BYTES || is_link($temporaryPath)) {
            throw new \InvalidArgumentException('Choose a valid media ZIP within the upload size limit.');
        }
        $before=@lstat($temporaryPath);
        if (!is_array($before) || ($before['mode']&0170000)!==0100000 || $before['size']!==$reportedSize) {
            throw new \InvalidArgumentException('Uploaded media ZIP is missing, unsafe, or changed.');
        }
        $target=$this->newArchivePath($directory,'upload');
        $input=@fopen($temporaryPath,'rb'); $output=@fopen($target,'x+b');
        if ($input===false || $output===false) {
            if (is_resource($input)) { fclose($input); }
            if (is_resource($output)) { fclose($output); }
            throw new \RuntimeException('Unable to stage uploaded media ZIP privately.');
        }
        $success=false;
        try {
            if (!@chmod($target,0600)) { throw new \RuntimeException('Unable to secure uploaded media ZIP permissions.'); }
            if ($this->archiveCount($directory)>=3) { throw new \InvalidArgumentException('Private session archive limit reached.'); }
            $opened=fstat($input); $written=0;
            if (!is_array($opened) || $opened['dev']!==$before['dev'] || $opened['ino']!==$before['ino']) {
                throw new \InvalidArgumentException('Uploaded media ZIP changed while opening.');
            }
            while (!feof($input)) {
                $chunk=fread($input,self::CHUNK_BYTES);
                if ($chunk===false) { throw new \RuntimeException('Unable to read uploaded media ZIP.'); }
                if ($chunk==='') { break; }
                $written+=strlen($chunk);
                if ($written>$reportedSize || $written>self::MAX_ARCHIVE_BYTES) { throw new \InvalidArgumentException('Uploaded media ZIP exceeds its size limit.'); }
                $offset=0;
                while ($offset<strlen($chunk)) {
                    $count=fwrite($output,substr($chunk,$offset));
                    if ($count===false || $count===0) { throw new \RuntimeException('Unable to stage uploaded media ZIP.'); }
                    $offset+=$count;
                }
            }
            $after=fstat($input);
            if ($written!==$reportedSize || !is_array($after) || $after['dev']!==$before['dev'] || $after['ino']!==$before['ino']
                || !fflush($output)) { throw new \InvalidArgumentException('Uploaded media ZIP changed or was truncated.'); }
            $success=true;
        } finally {
            fclose($input); fclose($output);
            if (!$success) { @unlink($target); }
        }
        return basename($target);
    }

    public function newArchivePath(string $directory,string $purpose='export'): string
    {
        if (!in_array($purpose,['export','upload'],true) || $this->canonicalDirectory($directory)===false) {
            throw new \InvalidArgumentException('A private media workspace is required.');
        }
        return $directory.DIRECTORY_SEPARATOR.$purpose.'-'.bin2hex(random_bytes(24)).'.zip';
    }

    public function resolve(string $directory,string $name): string
    {
        if (!preg_match('/^(?:export|upload)-[a-f0-9]{48}\.zip$/D',$name) || $this->canonicalDirectory($directory)===false) {
            throw new \InvalidArgumentException('Session media archive is unavailable.');
        }
        $path=$directory.DIRECTORY_SEPARATOR.$name; $stat=@lstat($path);
        if (!is_array($stat) || ($stat['mode']&0170000)!==0100000 || ($stat['mode']&0077)!==0
            || $stat['size']<1 || $stat['size']>self::MAX_ARCHIVE_BYTES || is_link($path)) {
            throw new \InvalidArgumentException('Session media archive is missing or unsafe.');
        }
        return $path;
    }

    public function delete(string $directory,string $name): void
    {
        if (preg_match('/^(?:export|upload)-[a-f0-9]{48}\.zip$/D',$name) && $this->canonicalDirectory($directory)!==false) {
            @unlink($directory.DIRECTORY_SEPARATOR.$name);
            if (strpos($name,'upload-')===0) { @unlink(substr($directory.DIRECTORY_SEPARATOR.$name,0,-4).'.state'); }
        }
    }

    /** Persist bounded sealed plans/results beside the private ZIP, never in session data. */
    public function saveWorkflow(string $directory,string $name,array $workflow): void
    {
        $archive=$this->resolve($directory,$name);
        if (strpos($name,'upload-')!==0) { throw new \InvalidArgumentException('Only uploaded archives can hold an import workflow.'); }
        $json=json_encode($workflow,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        if (strlen($json)>4194304) { throw new \InvalidArgumentException('Media workflow state exceeds its size limit.'); }
        $state=substr($archive,0,-4).'.state';
        $temporary=$state.'.'.bin2hex(random_bytes(8)).'.tmp';
        $handle=@fopen($temporary,'x+b');
        if ($handle===false) { throw new \RuntimeException('Unable to secure media workflow state.'); }
        try {
            @chmod($temporary,0600); $offset=0;
            while ($offset<strlen($json)) {
                $written=fwrite($handle,substr($json,$offset));
                if ($written===false || $written===0) { throw new \RuntimeException('Unable to persist media workflow state.'); }
                $offset+=$written;
            }
            if (!fflush($handle)) { throw new \RuntimeException('Unable to persist media workflow state.'); }
        } catch (\Throwable $error) { fclose($handle); @unlink($temporary); throw $error; }
        fclose($handle);
        if (!@rename($temporary,$state)) { @unlink($temporary); throw new \RuntimeException('Unable to persist media workflow state.'); }
        @chmod($state,0600);
    }

    public function loadWorkflow(string $directory,string $name): ?array
    {
        $archive=$this->resolve($directory,$name);
        if (strpos($name,'upload-')!==0) { return null; }
        $state=substr($archive,0,-4).'.state'; $stat=@lstat($state);
        if (!is_array($stat)) { return null; }
        if (($stat['mode']&0170000)!==0100000 || ($stat['mode']&0077)!==0 || $stat['size']>4194304 || is_link($state)) {
            throw new \InvalidArgumentException('Private media workflow state is unsafe.');
        }
        $decoded=json_decode((string)file_get_contents($state),true,64,JSON_THROW_ON_ERROR);
        return is_array($decoded)?$decoded:null;
    }

    private function canonicalDirectory(string $directory)
    {
        $real=realpath($directory); $stat=$real===false?false:@lstat($real);
        return $real!==false && $real===$directory && is_array($stat) && ($stat['mode']&0170000)===0040000
            && ($stat['mode']&0077)===0 && !is_link($directory)
            && (!function_exists('posix_geteuid') || fileowner($real)===posix_geteuid())?$real:false;
    }

    private function pruneExpiredWorkspaces(string $base,string $current): void
    {
        foreach (scandir($base)?:[] as $name) {
            if ($name==='.' || $name==='..' || $name===$current || !preg_match('/^[a-f0-9]{64}$/D',$name)) { continue; }
            $directory=$base.DIRECTORY_SEPARATOR.$name; $stat=@lstat($directory);
            if (!is_array($stat) || ($stat['mode']&0170000)!==0040000 || ($stat['mode']&0077)!==0
                || is_link($directory) || $stat['mtime']>time()-600) { continue; }
            foreach (scandir($directory)?:[] as $archive) {
                if (preg_match('/^upload-[a-f0-9]{48}\.state$/D',$archive)) {
                    $statePath=$directory.DIRECTORY_SEPARATOR.$archive; $state=@lstat($statePath);
                    if (is_array($state) && ($state['mode']&0170000)===0100000 && ($state['mode']&0077)===0 && !is_link($statePath)) { @unlink($statePath); }
                    continue;
                }
                if (!preg_match('/^(?:export|upload)-[a-f0-9]{48}\.zip$/D',$archive)) { continue; }
                $path=$directory.DIRECTORY_SEPARATOR.$archive; $file=@lstat($path);
                if (is_array($file) && ($file['mode']&0170000)===0100000 && ($file['mode']&0077)===0 && !is_link($path)) { @unlink($path); }
            }
            @rmdir($directory);
        }
    }

    private function pruneWorkspaceArchives(string $directory): void
    {
        foreach (scandir($directory)?:[] as $name) {
            if ($name==='.' || $name==='..') { continue; }
            $path=$directory.DIRECTORY_SEPARATOR.$name; $stat=@lstat($path);
            if (preg_match('/^upload-[a-f0-9]{48}\.state$/D',$name) && is_array($stat)
                && ($stat['mode']&0170000)===0100000 && ($stat['mode']&0077)===0 && !is_link($path)
                && $stat['mtime']>time()-600) { continue; }
            if (!preg_match('/^(?:export|upload)-[a-f0-9]{48}\.zip$/D',$name) || !is_array($stat)
                || ($stat['mode']&0170000)!==0100000 || ($stat['mode']&0077)!==0 || is_link($path)
                || $stat['mtime']<=time()-600) {
                if (is_array($stat) && ($stat['mode']&0170000)===0100000 && ($stat['mode']&0077)===0 && !is_link($path)) { @unlink($path); }
                continue;
            }
        }
    }

    private function archiveCount(string $directory): int
    {
        $count=0;
        foreach (scandir($directory)?:[] as $name) {
            if (preg_match('/^(?:export|upload)-[a-f0-9]{48}\.zip$/D',$name)) { ++$count; }
        }
        return $count;
    }
}
