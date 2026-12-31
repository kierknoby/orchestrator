<?php
declare(strict_types=1);
require __DIR__.'/../Engine/RecordingMediaVerifier.php';

use FreePBX\modules\Orchestrator\Engine\RecordingMediaVerifier;

$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'orchestrator-media-'.bin2hex(random_bytes(8));
if (!mkdir($root,0700)) { throw new RuntimeException('Unable to create synthetic media directory.'); }
function mediaCheck(bool $condition,string $message):void
{
    if (!$condition) { throw new RuntimeException('FAIL: '.$message); }
    echo "PASS: $message\n";
}
function mediaMkdir(string $path):void
{
    if (!mkdir($path,0700,true) && !is_dir($path)) { throw new RuntimeException('Unable to create fixture directory.'); }
}
function mediaCleanup(string $path):void
{
    if (is_link($path) || is_file($path)) { @unlink($path); return; }
    if (!is_dir($path)) { return; }
    foreach (scandir($path) as $entry) {
        if ($entry==='.' || $entry==='..') { continue; }
        mediaCleanup($path.DIRECTORY_SEPARATOR.$entry);
    }
    @rmdir($path);
}
try {
    mediaMkdir($root.'/en/custom');
    $audio='synthetic audio bytes';
    file_put_contents($root.'/en/custom/first.wav',$audio);
    file_put_contents($root.'/en/custom/second.wav','second synthetic audio');
    file_put_contents($root.'/en/custom/second.alaw','alternate format');
    mediaMkdir($root.'/en/custom/nonregular.wav');
    file_put_contents($root.'/en/custom/unreadable.wav','permission fixture');
    chmod($root.'/en/custom/unreadable.wav',0000);
    symlink($root.'/en/custom/first.wav',$root.'/en/custom/link.wav');
    symlink('/etc/passwd',$root.'/en/custom/outside.wav');

    $verifier=new RecordingMediaVerifier($root,['en','en_US'],['wav','alaw']);
    $result=$verifier->verify('custom/first&custom/second','en');
    mediaCheck(count($result['references'])===2 && $result['references'][0]['reference']==='custom/first',
        'reference ordering is preserved');
    mediaCheck($result['references'][0]['formats']['wav']['status']==='available'
        && $result['references'][0]['formats']['wav']['size_bytes']===strlen($audio)
        && $result['references'][0]['formats']['wav']['sha256']===hash('sha256',$audio),
        'available file reports size and SHA-256');
    mediaCheck($result['references'][1]['formats']['wav']['status']==='available'
        && $result['references'][1]['formats']['alaw']['status']==='available',
        'allowlisted format variants are checked');
    mediaCheck($verifier->verify('custom/absent','en')['references'][0]['status']==='missing',
        'missing reference is distinguished');
    mediaCheck($verifier->verify('custom/unreadable','en')['references'][0]['status']==='unreadable',
        'unreadable file is distinguished');
    mediaCheck($verifier->verify('custom/link','en')['references'][0]['status']==='unsafe'
        && $verifier->verify('custom/outside','en')['references'][0]['status']==='unsafe',
        'symbolic links are rejected');
    mediaCheck($verifier->verify('custom/nonregular','en')['references'][0]['status']==='unsafe',
        'non-regular filesystem entries are rejected');

    foreach (['/etc/passwd','../secret','custom/../secret','custom\\secret','custom/name.wav','custom//name'] as $unsafe) {
        $unsafeResult=$verifier->verify($unsafe,'en');
        mediaCheck($unsafeResult['references'][0]['status']==='unsafe'
            && !isset($unsafeResult['references'][0]['reference']),'unsafe reference is reported without echoing input');
    }
    try { $verifier->verify('custom/first','fr'); mediaCheck(false,'unapproved language rejected'); }
    catch (InvalidArgumentException $exception) { mediaCheck(true,'unapproved language rejected'); }
    try { new RecordingMediaVerifier($root,['en'],['wav','php']); mediaCheck(false,'unapproved format rejected'); }
    catch (InvalidArgumentException $exception) { mediaCheck(true,'unapproved format rejected'); }
    try { (new RecordingMediaVerifier($root,['en'],['wav']))->verify(implode('&',array_fill(0,RecordingMediaVerifier::MAX_REFERENCES+1,'custom/x')),'en'); mediaCheck(false,'reference count limit enforced'); }
    catch (InvalidArgumentException $exception) { mediaCheck(true,'reference count limit enforced'); }
    try { (new RecordingMediaVerifier($root,['en'],['wav','alaw','gsm','ulaw','sln']))
        ->verify(implode('&',array_fill(0,101,'custom/x')),'en'); mediaCheck(false,'candidate file-check limit enforced'); }
    catch (InvalidArgumentException $exception) { mediaCheck(true,'candidate file-check limit enforced'); }

    mediaMkdir($root.'/en/custom/oversized');
    $large=$root.'/en/custom/too-large.wav';
    $handle=fopen($large,'wb');
    ftruncate($handle,RecordingMediaVerifier::MAX_FILE_BYTES+1);
    fclose($handle);
    mediaCheck($verifier->verify('custom/too-large','en')['references'][0]['formats']['wav']['status']==='unsafe',
        'per-file size limit enforced before content read');
    $overAggregate=new RecordingMediaVerifier($root,['en'],['wav'],100,500);
    $aggregateFiles=[];
    for ($i=0;$i<6;++$i) {
        $reference='custom/aggregate-'.$i;
        $file=$root.'/en/'.$reference.'.wav';
        file_put_contents($file,str_repeat('x',100));
        $aggregateFiles[]=$reference;
    }
    $aggregateResult=$overAggregate->verify(implode('&',$aggregateFiles),'en');
    mediaCheck($aggregateResult['references'][0]['formats']['wav']['status']==='available'
        && $aggregateResult['references'][5]['formats']['wav']['status']==='unsafe'
        && $aggregateResult['hashed_bytes']===500,
        'aggregate size limit stops hashing after the configured ceiling');

    $serialized=json_encode($result,JSON_THROW_ON_ERROR);
    mediaCheck(strpos($serialized,$root)===false && strpos($serialized,'/etc/passwd')===false,
        'results do not expose absolute filesystem paths');
    mediaCheck(strpos(file_get_contents(__DIR__.'/../Engine/RecordingMediaVerifier.php'),'fileStatus(')===false,
        'verifier has no native fileStatus call');
} finally {
    chmod($root.'/en/custom/unreadable.wav',0600);
    mediaCleanup($root);
}
