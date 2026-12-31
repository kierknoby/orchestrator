<?php
declare(strict_types=1);

require_once __DIR__.'/../Engine/RecordingMediaCaptureWorkflow.php';
require_once __DIR__.'/../Engine/RecordingMediaArchive.php';
require_once __DIR__.'/../Engine/RecordingMediaArchiveInspector.php';

use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaArchive;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaArchiveInspector;
use FreePBX\modules\Orchestrator\Engine\RecordingMediaCaptureWorkflow;

function inspectCheck(bool $ok,string $message):void
{
    if (!$ok) { throw new RuntimeException('FAIL: '.$message); }
    echo "PASS: $message\n";
}
function inspectorStoredEntries(string $path):array
{
    $bytes=(string)file_get_contents($path); $offset=0; $entries=[];
    while (substr($bytes,$offset,4)==="PK\x03\x04") {
        $header=unpack('Vsig/vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vname/vextra',substr($bytes,$offset,30));
        if (!$header || $header['method']!==0 || $header['compressed']!==$header['size']) { throw new RuntimeException('Unexpected fixture ZIP encoding.'); }
        $name=substr($bytes,$offset+30,$header['name']);
        $entries[$name]=substr($bytes,$offset+30+$header['name']+$header['extra'],$header['size']);
        $offset+=30+$header['name']+$header['extra']+$header['size'];
    }
    return $entries;
}
function writeDeflatedZip(string $path,array $entries,string $lieAboutPath,string $payload,int $declaredSize):void
{
    $locals=''; $central=''; $count=0;
    foreach ($entries as $name=>$plain) {
        if ($name===$lieAboutPath) { $plain=$payload; }
        $compressed=gzdeflate($plain,6); $actualSize=strlen($plain); $storedSize=$name===$lieAboutPath?$declaredSize:$actualSize;
        $crc=(int)sprintf('%u',crc32($plain)); $offset=strlen($locals); $nameLength=strlen($name);
        $locals.=pack('VvvvvvVVVvv',0x04034b50,20,0x0800,8,0,0,$crc,strlen($compressed),$storedSize,$nameLength,0).$name.$compressed;
        $central.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0x0800,8,0,0,$crc,strlen($compressed),$storedSize,$nameLength,0,0,0,0,0,$offset).$name;
        ++$count;
    }
    $centralOffset=strlen($locals); $centralSize=strlen($central);
    file_put_contents($path,$locals.$central.pack('VvvvvVVv',0x06054b50,0,0,$count,$count,$centralSize,$centralOffset,0));
}
function expectRejected(RecordingMediaArchiveInspector $inspector,string $path,string $message):void
{
    try { $inspector->inspect($path); throw new RuntimeException('Malformed archive was accepted: '.$message); }
    catch (InvalidArgumentException $expected) { inspectCheck(true,$message); }
}

$temporary=sys_get_temp_dir().'/orchestrator-media-inspector-'.bin2hex(random_bytes(8));
if (!mkdir($temporary,0700)) { throw new RuntimeException('Cannot create inspector contract workspace.'); }
try {
    $sounds=$temporary.'/sounds'; mkdir($sounds.'/en/custom',0700,true);
    $audio='synthetic inspector payload'; $audio2='synthetic second inspector payload';
    file_put_contents($sounds.'/en/custom/after-01.wav',$audio);
    file_put_contents($sounds.'/en/custom/after-02.wav',$audio2);
    $capture=(string)file_get_contents(__DIR__.'/fixtures/recordings.json');
    $envelope=ConfigurationCapture::encode((new RecordingMediaCaptureWorkflow())->build($capture,$sounds,['en','en_US'],['wav']));
    $archivePath=$temporary.'/valid.zip';
    (new RecordingMediaArchive())->export($envelope,$sounds,['After Hours'],$archivePath,true);
    $inspector=new RecordingMediaArchiveInspector();
    $result=$inspector->inspect($archivePath);
    inspectCheck($result['status']==='archive_valid' && $result['files']===4 && $result['audio_bytes']===strlen($audio)+strlen($audio2),
        'valid portable archive is verified without extracting files');
    inspectCheck($result['configuration_capture']['profile']==='recordings'
        && $result['media_manifest']['version']===1 && count($result['inventory'])===3,
        'inspection returns validated capture, bound manifest, and verified inventory');

    $entries=inspectorStoredEntries($archivePath);
    $tampered=$entries; $tampered['audio/en/custom/after-01.wav'][0]=chr(ord($tampered['audio/en/custom/after-01.wav'][0])^1);
    $tamperedPath=$temporary.'/tampered.zip';
    // Preserve the valid ZIP structure while changing just one included payload byte.
    $validBytes=(string)file_get_contents($archivePath); $changed=str_replace($audio,chr(ord($audio[0])^1).substr($audio,1),$validBytes);
    file_put_contents($tamperedPath,$changed);
    expectRejected($inspector,$tamperedPath,'tampered audio payload is rejected by checksum/CRC verification');

    $second='audio/en/custom/after-02.wav'; $first='audio/en/custom/after-01.wav';
    $duplicateEntries=$entries;
    $duplicateEntries[$first]=$duplicateEntries[$second];
    unset($duplicateEntries[$second]);
    $local=''; $directory=''; $offset=0;
    foreach ($duplicateEntries as $name=>$data) {
        $crc=(int)sprintf('%u',crc32($data)); $length=strlen($data); $nameLength=strlen($name);
        $localRecord=pack('VvvvvvVVVvv',0x04034b50,20,0x0800,0,0,0,$crc,$length,$length,$nameLength,0).$name.$data;
        $local.=$localRecord;
        $directory.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0x0800,0,0,0,$crc,$length,$length,$nameLength,0,0,0,0,0,$offset).$name;
        $offset=strlen($local);
    }
    $directoryOffset=strlen($local); $directorySize=strlen($directory); $count=count($duplicateEntries);
    $duplicateBytes=$local.$directory.pack('VvvvvVVv',0x06054b50,0,0,$count,$count,$directorySize,$directoryOffset,0);
    $duplicatePath=$temporary.'/duplicate.zip'; file_put_contents($duplicatePath,$duplicateBytes);
    expectRejected($inspector,$duplicatePath,'duplicate ZIP entries are rejected');

    $unsafeBytes=str_replace('audio/en/custom/after-01.wav','audio\\en/custom/after-01.wav',$validBytes);
    $unsafePath=$temporary.'/unsafe-path.zip'; file_put_contents($unsafePath,$unsafeBytes);
    expectRejected($inspector,$unsafePath,'unsafe archive paths are rejected');

    $truncatedPath=$temporary.'/truncated.zip'; file_put_contents($truncatedPath,substr($validBytes,0,-12));
    expectRejected($inspector,$truncatedPath,'truncated malformed ZIP archives are rejected');

    $bombPath=$temporary.'/metadata-lie.zip';
    writeDeflatedZip($bombPath,$entries,'audio/en/custom/after-01.wav',str_repeat('A',2097152),strlen($audio));
    expectRejected($inspector,$bombPath,'actual decompressed bytes are checked against declared ZIP sizes');

    $extra=$entries; $extra['unindexed.txt']='unrelated';
    $extraPath=$temporary.'/unindexed.zip';
    // Add a valid-looking ZIP entry by exporting original metadata and rebuilding a stored ZIP locally.
    $local=''; $directory=''; $offset=0;
    foreach ($extra as $name=>$data) {
        $crc=(int)sprintf('%u',crc32($data)); $length=strlen($data); $nameLength=strlen($name);
        $localRecord=pack('VvvvvvVVVvv',0x04034b50,20,0x0800,0,0,0,$crc,$length,$length,$nameLength,0).$name.$data;
        $local.=$localRecord;
        $directory.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,20,20,0x0800,0,0,0,$crc,$length,$length,$nameLength,0,0,0,0,0,$offset).$name;
        $offset=strlen($local);
    }
    $directoryOffset=strlen($local); $directorySize=strlen($directory); $count=count($extra);
    file_put_contents($extraPath,$local.$directory.pack('VvvvvVVv',0x06054b50,0,0,$count,$count,$directorySize,$directoryOffset,0));
    expectRejected($inspector,$extraPath,'unindexed archive entries are rejected');

    $symlinkPath=$temporary.'/archive-link.zip'; symlink($archivePath,$symlinkPath);
    expectRejected($inspector,$symlinkPath,'symbolic-link archive inputs are rejected');
} finally {
    $remove=function(string $path)use(&$remove):void {
        if (is_link($path) || is_file($path)) { unlink($path); return; }
        if (!is_dir($path)) { return; }
        foreach (scandir($path)?:[] as $entry) { if ($entry!=='.' && $entry!=='..') { $remove($path.DIRECTORY_SEPARATOR.$entry); } }
        rmdir($path);
    };
    $remove($temporary);
}
