<?php
declare(strict_types=1);

require __DIR__.'/../Engine/CommandCompiler.php';

use FreePBX\modules\Orchestrator\Engine\CommandCompiler;

$compiler=new CommandCompiler();
$checks=0;
function check(bool $condition,string $message):void
{
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: '.$message); }
    ++$checks;
    echo "PASS: $message\n";
}
function runCheck(array $command,string $label):void
{
    $descriptors=[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']];
    $process=proc_open($command,$descriptors,$pipes);
    if (!is_resource($process)) { throw new RuntimeException('Unable to start '.$label.'.'); }
    fclose($pipes[0]);
    $stdout=stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr=stream_get_contents($pipes[2]); fclose($pipes[2]);
    $status=proc_close($process);
    check($status===0,$label.($status===0?'':': '.trim((string)$stdout.' '.(string)$stderr)));
}
function verifyGeneratedCommand(string $command,string $label):void
{
    $scriptPath=tempnam(sys_get_temp_dir(),'orchestrator-contract-script-');
    $payloadPath=tempnam(sys_get_temp_dir(),'orchestrator-contract-payload-');
    if ($scriptPath===false || $payloadPath===false) { throw new RuntimeException('Unable to create temporary contract files.'); }
    try {
        if (file_put_contents($scriptPath,$command)!==strlen($command)) { throw new RuntimeException('Unable to write generated shell script.'); }
        runCheck(['bash','-n',$scriptPath],$label.' passes bash -n');

        $opening="<<'ORCHESTRATOR_PAYLOAD_V2'\n";
        $closing="\nORCHESTRATOR_PAYLOAD_V2\n";
        $start=strpos($command,$opening);
        if ($start===false) { throw new RuntimeException($label.' has no payload heredoc.'); }
        $start+=strlen($opening);
        $end=strpos($command,$closing,$start);
        if ($end===false) { throw new RuntimeException($label.' has no payload terminator.'); }
        $payload=substr($command,$start,$end-$start)."\n";
        if (!preg_match("/printf '%s  %s\\\\n' '([a-f0-9]{64})'/",$command,$match)) {
            throw new RuntimeException($label.' has no embedded payload SHA-256.');
        }
        check(hash_equals($match[1],hash('sha256',$payload)),$label.' embedded payload SHA-256 matches exact payload bytes');
        if (file_put_contents($payloadPath,$payload)!==strlen($payload)) { throw new RuntimeException('Unable to write extracted PHP payload.'); }
        runCheck([PHP_BINARY,'-l',$payloadPath],$label.' embedded payload passes PHP lint');
    } finally {
        if (is_file($scriptPath)) { unlink($scriptPath); }
        if (is_file($payloadPath)) { unlink($payloadPath); }
    }
}

$profiles=$compiler->profiles();
foreach ($profiles as $profile=>$sections) {
    $manifest=$compiler->describe($profile);
    check($manifest['profile']===$profile && !$manifest['guarded'],'inspection command generated for profile '.$profile);
    verifyGeneratedCommand($manifest['command'],'profile '.$profile);
}
foreach ($profiles as $profile=>$sections) {
    $hashes=array_fill_keys($sections,str_repeat('a',64));
    $manifest=$compiler->describe($profile,['source'=>'contract-target','hashes'=>$hashes]);
    check($manifest['profile']===$profile && $manifest['guarded'],'guarded pre-flight command generated for profile '.$profile);
    verifyGeneratedCommand($manifest['command'],'guarded profile '.$profile);
}

echo "$checks checks passed; no collector was executed.\n";
