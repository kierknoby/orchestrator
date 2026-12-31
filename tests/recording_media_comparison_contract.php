<?php
declare(strict_types=1);
require __DIR__.'/../Engine/RecordingMediaComparison.php';

use FreePBX\modules\Orchestrator\Engine\RecordingMediaComparison;

function comparisonCheck(bool $condition,string $message):void
{
    if (!$condition) { throw new RuntimeException('FAIL: '.$message); }
    echo "PASS: $message\n";
}
function mediaAvailable(string $bytes):array
{
    return ['status'=>'available','size_bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)];
}
function mediaUnavailable(string $status):array
{
    $result=['status'=>$status];
    if ($status==='unsafe') { $result['reason']='symbolic_link'; }
    return $result;
}
function mediaReference(string $reference,array $formats):array
{
    $statuses=array_column($formats,'status');
    $status=in_array('unsafe',$statuses,true)?'unsafe':(in_array('unreadable',$statuses,true)?'unreadable':(in_array('available',$statuses,true)?'available':'missing'));
    return ['reference'=>$reference,'status'=>$status,'formats'=>$formats];
}
function mediaResult(array $references,string $language='en'):array
{
    foreach ($references as &$reference) {
        foreach (['wav','alaw'] as $format) {
            if (!isset($reference['formats'][$format])) { $reference['formats'][$format]=mediaUnavailable('missing'); }
        }
    }
    unset($reference);
    $files=0; $bytes=0;
    foreach ($references as $reference) {
        foreach (($reference['formats']??[]) as $variant) {
            ++$files;
            if ($variant['status']==='available') { $bytes+=$variant['size_bytes']; }
        }
    }
    return ['language'=>$language,'references'=>$references,'candidate_file_count'=>$files,'hashed_bytes'=>$bytes];
}

$source=mediaResult([
    mediaReference('custom/first',['wav'=>mediaAvailable('same bytes'),'alaw'=>mediaUnavailable('missing')]),
    mediaReference('custom/second',['wav'=>mediaAvailable('source bytes')]),
    mediaReference('custom/source-unreadable',['wav'=>mediaUnavailable('unreadable')]),
    mediaReference('custom/source-missing',['wav'=>mediaAvailable('source file exists')]),
    mediaReference('custom/source-unsafe',['wav'=>mediaUnavailable('unsafe')]),
]);
$target=mediaResult([
    mediaReference('custom/first',['wav'=>mediaAvailable('same bytes'),'alaw'=>mediaAvailable('target-only variant')]),
    mediaReference('custom/second',['wav'=>mediaAvailable('different bytes')]),
    mediaReference('custom/source-unreadable',['wav'=>mediaAvailable('now present')]),
    mediaReference('custom/source-missing',['wav'=>mediaUnavailable('missing')]),
    mediaReference('custom/source-unsafe',['wav'=>mediaUnavailable('unsafe')]),
    mediaReference('custom/extra',['wav'=>mediaAvailable('extra target media')]),
]);
$comparison=(new RecordingMediaComparison())->compare($source,$target);
comparisonCheck(array_column($comparison['references'],'reference')===array_column($source['references'],'reference'),
    'source logical reference order is preserved');
comparisonCheck($comparison['references'][0]['formats']['wav']['status']==='matching',
    'matching SHA-256 classifies as matching');
comparisonCheck($comparison['references'][0]['formats']['alaw']['status']==='unverifiable'
    && $comparison['references'][0]['formats']['alaw']['source_status']==='missing',
    'missing source media remains unverifiable when target has a file');
comparisonCheck($comparison['references'][1]['formats']['wav']['status']==='different',
    'different SHA-256 classifies as different');
comparisonCheck($comparison['references'][2]['formats']['wav']['status']==='unverifiable'
    && $comparison['references'][2]['formats']['wav']['source_status']==='unreadable',
    'unavailable source media remains distinguishable from target absence');
comparisonCheck($comparison['references'][3]['formats']['wav']['status']==='missing'
    && $comparison['references'][3]['formats']['wav']['target_status']==='missing'
    && $comparison['references'][3]['formats']['alaw']['status']==='unverifiable',
    'available source with missing target is classified missing');
comparisonCheck($comparison['references'][4]['formats']['wav']['status']==='unverifiable'
    && $comparison['references'][4]['formats']['wav']['source_status']==='unsafe',
    'unsafe source media is classified unverifiable');
comparisonCheck(count($comparison['additional_target_media'])===1
    && $comparison['additional_target_media'][0]['reference']==='custom/extra'
    && $comparison['deletion_proposed']===false && $comparison['corrective_operations']===false,
    'additional target media is reported without deletion or correction proposals');

$engine=new RecordingMediaComparison();
$bad=$source; $bad['references'][]=$bad['references'][0];
try { $engine->compare($bad,$target); comparisonCheck(false,'duplicate logical references rejected'); }
catch (InvalidArgumentException $exception) { comparisonCheck(true,'duplicate logical references rejected'); }
$bad=$source; $bad['references'][0]['formats']['wav']['sha256']='bad';
try { $engine->compare($bad,$target); comparisonCheck(false,'malformed available checksum rejected'); }
catch (InvalidArgumentException $exception) { comparisonCheck(true,'malformed available checksum rejected'); }
$bad=$source; $bad['references'][0]['status']='missing';
try { $engine->compare($bad,$target); comparisonCheck(false,'inconsistent summary status rejected'); }
catch (InvalidArgumentException $exception) { comparisonCheck(true,'inconsistent summary status rejected'); }
$bad=$source; $bad['references'][0]['reference']='../escape';
try { $engine->compare($bad,$target); comparisonCheck(false,'unsafe reference rejected'); }
catch (InvalidArgumentException $exception) { comparisonCheck(true,'unsafe reference rejected'); }
$bad=$target; $bad['language']='en_US';
try { $engine->compare($source,$bad); comparisonCheck(false,'mismatched language contexts rejected'); }
catch (InvalidArgumentException $exception) { comparisonCheck(true,'mismatched language contexts rejected'); }
$bad=$target; $bad['references'][0]['formats']['wav']['absolute_path']='/tmp/media.wav';
try { $engine->compare($source,$bad); comparisonCheck(false,'unexpected filesystem metadata rejected'); }
catch (InvalidArgumentException $exception) { comparisonCheck(true,'unexpected filesystem metadata rejected'); }
comparisonCheck(strpos(file_get_contents(__DIR__.'/../Engine/RecordingMediaComparison.php'),'file_get_contents(')===false
    && strpos(file_get_contents(__DIR__.'/../Engine/RecordingMediaComparison.php'),'hash_file(')===false,
    'comparison engine performs no filesystem reads or checksum calculation');
