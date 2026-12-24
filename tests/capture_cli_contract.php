<?php
declare(strict_types=1);

namespace Symfony\Component\Console\Command {
    class Command
    {
        public $name='';
        public $description='';
        public $arguments=[];
        public $options=[];
        protected function configure():void {}
        public function setName(string $name):self { $this->name=$name; return $this; }
        public function setDescription(string $description):self { $this->description=$description; return $this; }
        public function addArgument(string $name,$mode,string $description):self { $this->arguments[$name]=$description; return $this; }
        public function addOption(string $name,$shortcut,$mode,string $description,$default=null):self { $this->options[$name]=$default; return $this; }
    }
}
namespace Symfony\Component\Console\Input {
    class InputArgument { const REQUIRED=1; const OPTIONAL=2; }
    class InputOption { const VALUE_REQUIRED=1; }
    interface InputInterface { public function getArgument(string $name); public function getOption(string $name); }
}
namespace Symfony\Component\Console\Output {
    interface OutputInterface
    {
        const OUTPUT_RAW=1;
        public function write($messages,bool $newline=false,$options=0):void;
        public function writeln($messages,$options=0):void;
    }
}
namespace {
    require __DIR__.'/../Engine/OrchestrationEngine.php';
    require __DIR__.'/../Console/Orchestrator.class.php';

    use FreePBX\Console\Command\Orchestrator;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Output\OutputInterface;

    final class ContractInput implements InputInterface
    {
        private $arguments;
        private $options;
        public function __construct(array $arguments,array $options) { $this->arguments=$arguments; $this->options=$options; }
        public function getArgument(string $name) { return $this->arguments[$name]??null; }
        public function getOption(string $name) { return $this->options[$name]??null; }
    }
    final class ContractOutput implements OutputInterface
    {
        public $content='';
        public function write($messages,bool $newline=false,$options=0):void { $this->content.=(string)$messages.($newline?"\n":''); }
        public function writeln($messages,$options=0):void { $this->content.=(string)$messages."\n"; }
    }
    function assertContract(bool $condition,string $message):void
    {
        if (!$condition) { throw new RuntimeException('FAIL: '.$message); }
        echo "PASS: $message\n";
    }
    function invokeCommand(string $action,string $profile='all'):array
    {
        $command=new Orchestrator();
        $configure=new ReflectionMethod($command,'configure'); $configure->setAccessible(true); $configure->invoke($command);
        $execute=new ReflectionMethod($command,'execute'); $execute->setAccessible(true);
        $output=new ContractOutput();
        $status=$execute->invoke($command,new ContractInput(['action'=>$action,'reference'=>null,'target'=>null],['profile'=>$profile,'mapping'=>null]),$output);
        return [$status,$output->content,$command];
    }

    $temporary=sys_get_temp_dir().'/orchestrator-capture-cli-'.bin2hex(random_bytes(8));
    if (!mkdir($temporary,0700)) { throw new RuntimeException('Unable to create isolated test directory.'); }
    $originalPath=getenv('PATH')?:'/usr/bin:/bin';
    try {
        $reference=(string)file_get_contents(__DIR__.'/fixtures/reference.json');
        $capturePath=$temporary.'/fixture.json';
        file_put_contents($capturePath,$reference);
        $fakePhp=$temporary.'/php';
        $fakePhpSource="#!/bin/sh\nif [ \"\${1:-}\" = '-l' ]; then exit 0; fi\ncase \"\${ORCHESTRATOR_FAKE_MODE:-capture}\" in\n  capture) cat \"\$ORCHESTRATOR_FAKE_CAPTURE\" ;;\n  failure) echo 'synthetic private diagnostic' >&2; exit 7 ;;\n  large) head -c 2097153 /dev/zero ;;\nesac\n";
        file_put_contents($fakePhp,$fakePhpSource);
        chmod($fakePhp,0700);
        putenv('PATH='.$temporary.PATH_SEPARATOR.$originalPath);
        putenv('ORCHESTRATOR_FAKE_CAPTURE='.$capturePath);
        putenv('ORCHESTRATOR_FAKE_MODE=capture');

        [$status,$output,$command]=invokeCommand('capture','all');
        $captured=json_decode(trim($output),true,16,JSON_THROW_ON_ERROR);
        assertContract($status===0 && $captured['schema']===2 && $captured['profile']==='all','capture action returns validated schema-2 JSON');
        assertContract(strpos($command->arguments['action'],'capture')!==false,'CLI advertises capture action');

        [$status,$output]=invokeCommand('capture','unregistered');
        assertContract($status===1 && strpos($output,'Unknown capture profile.')!==false,'capture rejects unregistered profile cleanly');

        [$status,$output]=invokeCommand('collect','all');
        assertContract($status===0 && strpos($output,'ORCHESTRATOR_PAYLOAD_V2')!==false,'collect still emits portable inspection script');

        putenv('ORCHESTRATOR_FAKE_MODE=failure');
        [$status,$output]=invokeCommand('capture','identity');
        assertContract($status===1 && strpos($output,'Local read-only collector failed')!==false
            && strpos($output,'synthetic private diagnostic')===false,'collector failure is clean and sensitive stderr is not exposed');

        putenv('ORCHESTRATOR_FAKE_MODE=large');
        [$status,$output]=invokeCommand('capture','identity');
        assertContract($status===1 && strpos($output,'output exceeds 2 MB')!==false,'collector output limit enforced');

        $compiler=new \FreePBX\modules\Orchestrator\Engine\CommandCompiler();
        $command=$compiler->compile('identity');
        $manifest=(new \FreePBX\modules\Orchestrator\Engine\CommandCompiler())->describe('identity');
        $payloadStart=strpos($manifest['command'],"<<'ORCHESTRATOR_PAYLOAD_V2'\n")+strlen("<<'ORCHESTRATOR_PAYLOAD_V2'\n");
        $payloadEnd=strpos($manifest['command'],"\nORCHESTRATOR_PAYLOAD_V2\n",$payloadStart);
        $payload=substr($manifest['command'],$payloadStart,$payloadEnd-$payloadStart);
        $tampered=$payload."\necho 'untrusted';\n";
        assertContract(hash_equals($manifest['payload_sha256'],hash('sha256',$payload."\n"))
            && !hash_equals($manifest['payload_sha256'],hash('sha256',$tampered)),'modified payload cannot match compiled checksum');
        echo "7 CLI capture contract checks passed; fake PHP prevented collector/database execution.\n";
    } finally {
        putenv('PATH='.$originalPath);
        putenv('ORCHESTRATOR_FAKE_CAPTURE');
        putenv('ORCHESTRATOR_FAKE_MODE');
        foreach (glob($temporary.'/*')?:[] as $path) { if (is_file($path)) { unlink($path); } }
        rmdir($temporary);
    }
}
