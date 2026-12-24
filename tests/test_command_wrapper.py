"""Exercise the actual shell wrapper using a fake PHP executable, no PBX."""
import hashlib
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

TEMPLATE=(Path(__file__).resolve().parents[1]/'collectors/command-wrapper.sh.tpl').read_text()
PAYLOAD="<?php\necho 'synthetic';\n"

def assemble(source, digest=None):
    return TEMPLATE.replace('@@ORCHESTRATOR_SOURCE@@',source.rstrip('\n')).replace(
        '@@ORCHESTRATOR_SHA256@@',digest or hashlib.sha256(source.encode()).hexdigest())

class CommandWrapperTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory()
        self.path=Path(self.temp.name)
        self.log=self.path/'log'
        stub=self.path/'php'
        stub.write_text('#!/bin/sh\nprintf "%s\\n" "$1" >> "$ORCH_TEST_LOG"\nif [ "$1" != "-l" ]; then echo "synthetic"; fi\n')
        stub.chmod(0o700)
        self.env=dict(os.environ,PATH=str(self.path)+':'+os.environ['PATH'],ORCH_TEST_LOG=str(self.log))
    def tearDown(self):
        self.temp.cleanup()
    def run_wrapper(self,text):
        return subprocess.run(['bash','-c',text],env=self.env,capture_output=True,text=True,timeout=10)
    def test_integrity_then_lint_then_execution(self):
        command=assemble(PAYLOAD)
        self.assertEqual(subprocess.run(['bash','-n'],input=command,text=True,capture_output=True).returncode,0)
        result=self.run_wrapper(command)
        self.assertEqual(result.returncode,0,result.stderr)
        self.assertEqual(result.stdout,'synthetic\n')
        lines=self.log.read_text().splitlines()
        self.assertEqual(lines[0],'-l')
        self.assertTrue(lines[1].startswith('/tmp/orchestrator-inspection.'))
        self.assertFalse(Path(lines[1]).exists(),'owned temporary file must be removed')
    def test_corrupted_payload_never_invokes_php(self):
        result=self.run_wrapper(assemble(PAYLOAD.replace('synthetic','tampered'),hashlib.sha256(PAYLOAD.encode()).hexdigest()))
        self.assertNotEqual(result.returncode,0)
        self.assertFalse(self.log.exists())
        self.assertEqual(result.stdout,'')
    def test_failed_lint_never_executes_payload(self):
        stub=self.path/'php'
        stub.write_text('#!/bin/sh\nprintf "%s\\n" "$1" >> "$ORCH_TEST_LOG"\nexit 7\n')
        stub.chmod(0o700)
        result=self.run_wrapper(assemble(PAYLOAD))
        self.assertNotEqual(result.returncode,0)
        self.assertEqual(self.log.read_text().splitlines(),['-l'])
        self.assertEqual(result.stdout,'')
if __name__=='__main__': unittest.main()
