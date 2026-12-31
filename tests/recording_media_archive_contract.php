<?php
declare(strict_types=1);

require_once __DIR__.'/../Engine/RecordingMediaCaptureWorkflow.php';
require_once __DIR__.'/../Engine/RecordingMediaArchive.php';

use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaArchive;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaCaptureWorkflow;

function archiveCheck(bool $ok,string $message):void
{
    if (!$ok) { throw new RuntimeException('FAIL: '.$message); }
    echo "PASS: $message\n";
}
function zipStoredEntries(string $path):array
{
    $bytes=(string)file_get_contents($path); $offset=0; $entries=[]; $length=strlen($bytes);
    while ($offset+4<=$length && substr($bytes,$offset,4)==="PK\x03\x04") {
        $header=unpack('Vsig/vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vname/vextra',substr($bytes,$offset,30));
        if (!$header || $header['method']!==0 || $header['compressed']!==$header['size']) { throw new RuntimeException('Unexpected ZIP entry encoding.'); }
        $name=substr($bytes,$offset+30,$header['name']);
        $data=substr($bytes,$offset+30+$header['name']+$header['extra'],$header['size']);
        if (strlen($data)!==$header['size'] || hash('crc32b',$data)!==sprintf('%08x',$header['crc'])) { throw new RuntimeException('ZIP entry integrity mismatch.'); }
        $entries[$name]=$data;
        $offset+=30+$header['name']+$header['extra']+$header['size'];
    }
    if (substr($bytes,$offset,4)!=="PK\x01\x02") { throw new RuntimeException('ZIP central directory missing.'); }
    return $entries;
}

$temporary=sys_get_temp_dir().'/orchestrator-media-archive-'.bin2hex(random_bytes(8));
if (!mkdir($temporary,0700)) { throw new RuntimeException('Cannot create archive contract workspace.'); }
try {
    $sounds=$temporary.'/sounds';
    mkdir($sounds.'/en/custom',0700,true);
    mkdir($sounds.'/en_US/custom',0700,true);
    mkdir($sounds.'/en/sounds/digits',0700,true);
    $one='synthetic authorised greeting'; $two='synthetic authorised alternative';
    file_put_contents($sounds.'/en/custom/after-01.wav',$one);
    file_put_contents($sounds.'/en/custom/after-02.wav',$two);
    file_put_contents($sounds.'/en/sounds/digits/one.wav','unrelated standard sound');
    $capture=(string)file_get_contents(__DIR__.'/fixtures/recordings.json');
    $envelope=ConfigurationCapture::encode((new RecordingMediaCaptureWorkflow())->build($capture,$sounds,['en','en_US'],['wav']));
    $archive=new RecordingMediaArchive();
    $output=$temporary.'/selected-media.zip';
    try { $archive->export($envelope,$sounds,['After Hours'],$output,false); throw new RuntimeException('Unauthorised export unexpectedly succeeded.'); }
    catch (InvalidArgumentException $expected) { archiveCheck(!file_exists($output),'audio export requires an explicit authorization flag before output creation'); }

    $result=$archive->export($envelope,$sounds,['After Hours'],$output,true);
    $entries=zipStoredEntries($output);
    archiveCheck(($result['files']??0)===count($entries) && ($result['audio_bytes']??-1)===strlen($one)+strlen($two),
        'archive creation reports bounded file and audio-byte totals');
    $centralOutput=[];
    exec('zipinfo -1 '.escapeshellarg($output),$centralOutput,$centralStatus);
    archiveCheck($centralStatus===0 && count($centralOutput)===count($entries),
        'ZIP central directory enumerates every local file entry');
    archiveCheck(isset($entries['capture-media.json'],$entries['archive-index.json'],
        $entries['audio/en/custom/after-01.wav'],$entries['audio/en/custom/after-02.wav'])
        && !isset($entries['audio/en_US/custom/welcome-main.wav'])
        && !in_array('unrelated standard sound',array_values($entries),true),
        'archive contains the validated envelope and only selected custom references and available variants');
    $index=json_decode($entries['archive-index.json'],true,16,JSON_THROW_ON_ERROR);
    $indexed=[];
    foreach ($index['indexed_files'] as $file) { $indexed[$file['path']]=$file; }
    archiveCheck(isset($indexed['capture-media.json'],$indexed['audio/en/custom/after-01.wav'],$indexed['audio/en/custom/after-02.wav'])
        && count($indexed)===count($entries)-1,
        'archive index identifies each payload file other than the index itself');
    foreach ($indexed as $name=>$file) {
        archiveCheck(hash_equals($file['sha256'],hash('sha256',$entries[$name])) && $file['size_bytes']===strlen($entries[$name]),
            'archive index SHA-256 and size match '.$name);
    }
    archiveCheck((fileperms($output)&0777)===0600,'new archive is created with private permissions');
    $standardCaptureData=json_decode($capture,true,16,JSON_THROW_ON_ERROR);
    $standardCaptureData['sections']['recordings'][0][1]='sounds/digits/one';
    foreach ($standardCaptureData['sections'] as $name=>$rows) {
        usort($rows,static function($a,$b){return strcmp(ConfigurationCapture::encode($a),ConfigurationCapture::encode($b));});
        $standardCaptureData['sections'][$name]=$rows;
        $standardCaptureData['hashes'][$name]=hash('sha256',ConfigurationCapture::encode($rows));
    }
    $standardCaptureData['sections']['recordings'][0][4]='en';
    $standardCaptureData['sections']['recordings']=array_values($standardCaptureData['sections']['recordings']);
    $standardCaptureData['hashes']['recordings']=hash('sha256',ConfigurationCapture::encode($standardCaptureData['sections']['recordings']));
    $standardOnlyEnvelope=ConfigurationCapture::encode((new RecordingMediaCaptureWorkflow())->build(
        ConfigurationCapture::encode($standardCaptureData),$sounds,['en','en_US'],['wav']));
    try { $archive->export($standardOnlyEnvelope,$sounds,['After Hours'],$temporary.'/standard.zip',true); throw new RuntimeException('Standard sound package was accepted.'); }
    catch (InvalidArgumentException $expected) { archiveCheck(!file_exists($temporary.'/standard.zip'),'standard Asterisk sound references cannot be selected for archive export'); }
    exec('unzip -t '.escapeshellarg($output).' 2>&1',$unzipOutput,$unzipStatus);
    archiveCheck($unzipStatus===0,'generated archive passes an independent ZIP structure check');

    try { $archive->export($envelope,$sounds,['After Hours'],$output,true); throw new RuntimeException('Existing archive was overwritten.'); }
    catch (RuntimeException $expected) { archiveCheck(strpos($expected->getMessage(),'never overwritten')!==false,'existing output archive is never overwritten'); }
    try { $archive->export($envelope,$sounds,['Unknown Recording'],$temporary.'/unknown.zip',true); throw new RuntimeException('Unknown selection succeeded.'); }
    catch (InvalidArgumentException $expected) { archiveCheck(!file_exists($temporary.'/unknown.zip'),'selection must exactly match a validated recording identity'); }
    $noAvailableCaptureData=json_decode($capture,true,16,JSON_THROW_ON_ERROR);
    foreach ($noAvailableCaptureData['sections']['recordings'] as &$row) {
        if ($row[0]==='After Hours') { $row[1]='custom/not-present'; }
    }
    unset($row);
    foreach ($noAvailableCaptureData['sections'] as $name=>$rows) {
        usort($rows,static function($a,$b){return strcmp(ConfigurationCapture::encode($a),ConfigurationCapture::encode($b));});
        $noAvailableCaptureData['sections'][$name]=$rows;
        $noAvailableCaptureData['hashes'][$name]=hash('sha256',ConfigurationCapture::encode($rows));
    }
    $noAvailableCapture=ConfigurationCapture::encode($noAvailableCaptureData);
    $noAvailableEnvelope=ConfigurationCapture::encode((new RecordingMediaCaptureWorkflow())->build($noAvailableCapture,$sounds,['en','en_US'],['wav']));
    try { $archive->export($noAvailableEnvelope,$sounds,['After Hours'],$temporary.'/missing.zip',true); throw new RuntimeException('Recording without available variants was accepted.'); }
    catch (InvalidArgumentException $expected) { archiveCheck(!file_exists($temporary.'/missing.zip'),'selected recording must yield an available verified variant'); }
    $wrongCaptureEnvelope=json_decode($envelope,true,32,JSON_THROW_ON_ERROR);
    $wrongCaptureEnvelope['configuration_capture']['source']='different-source';
    try { $archive->export(ConfigurationCapture::encode($wrongCaptureEnvelope),$sounds,['After Hours'],$temporary.'/unbound.zip',true); throw new RuntimeException('Unbound manifest was accepted.'); }
    catch (InvalidArgumentException $expected) { archiveCheck(!file_exists($temporary.'/unbound.zip'),'archive export rejects a manifest detached from its configuration capture'); }
    $unsafeOutputDirectory=$temporary.'/unsafe-output';
    mkdir($unsafeOutputDirectory,0777);
    chmod($unsafeOutputDirectory,0777);
    try { $archive->export($envelope,$sounds,['After Hours'],$unsafeOutputDirectory.'/blocked.zip',true); throw new RuntimeException('Unsafe output directory was accepted.'); }
    catch (InvalidArgumentException $expected) { archiveCheck(!file_exists($unsafeOutputDirectory.'/blocked.zip'),'archive export rejects group/world-writable output directories'); }
    chmod($unsafeOutputDirectory,0700);

    unlink($sounds.'/en/custom/after-01.wav');
    file_put_contents($sounds.'/en/custom/after-01.wav','changed after verification');
    try { $archive->export($envelope,$sounds,['After Hours'],$temporary.'/changed.zip',true); throw new RuntimeException('Changed audio was exported.'); }
    catch (InvalidArgumentException $expected) { archiveCheck(!file_exists($temporary.'/changed.zip'),'export rejects changed audio whose checksum no longer matches the manifest'); }

    unlink($sounds.'/en/custom/after-01.wav');
    if (!symlink($sounds.'/en/custom/after-02.wav',$sounds.'/en/custom/after-01.wav')) { throw new RuntimeException('Cannot create symlink contract case.'); }
    try { $archive->export($envelope,$sounds,['After Hours'],$temporary.'/unsafe.zip',true); throw new RuntimeException('Unsafe audio was exported.'); }
    catch (InvalidArgumentException $expected) { archiveCheck(!file_exists($temporary.'/unsafe.zip'),'export rejects symlinked custom media'); }

    try { $archive->export($envelope,$sounds,['After Hours'],$temporary.'/no-parent/output.zip',true); throw new RuntimeException('Missing output directory was accepted.'); }
    catch (InvalidArgumentException $expected) { archiveCheck(true,'archive output requires an existing safe directory'); }
} finally {
    $remove=function(string $path)use(&$remove):void {
        if (is_link($path) || is_file($path)) { unlink($path); return; }
        if (!is_dir($path)) { return; }
        foreach (scandir($path)?:[] as $entry) { if ($entry!=='.' && $entry!=='..') { $remove($path.DIRECTORY_SEPARATOR.$entry); } }
        rmdir($path);
    };
    $remove($temporary);
}
