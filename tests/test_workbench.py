"""Browser tests against the isolated JS/DOM contract, not a live FreePBX GUI."""
import json
from pathlib import Path
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[1]
FIXTURES = ROOT / 'tests/fixtures'
MARKUP = """
<div id="orchestrator-workbench">
<textarea id="orchestrator-command" readonly>example inspection command</textarea>
<button id="orchestrator-copy" data-copy="orchestrator-command">Copy</button><span id="orchestrator-copy-status"></span>
<textarea id="orchestrator-reference" class="orchestrator-drop"></textarea>
<input type="file" id="orchestrator-reference-file" data-target="orchestrator-reference">
<textarea id="orchestrator-target" class="orchestrator-drop"></textarea>
<input type="file" id="orchestrator-target-file" data-target="orchestrator-target">
<p id="orchestrator-file-status"></p>
<textarea id="orchestrator-export" hidden readonly></textarea>
<button id="orchestrator-download">Download</button>
</div>
"""

def main():
    reference = (FIXTURES/'reference.json').read_text()
    target = (FIXTURES/'target.json').read_text()
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(args=['--no-sandbox'])
        page = browser.new_page(accept_downloads=True)
        page.set_content(MARKUP)
        page.locator('#orchestrator-export').evaluate('(el,value)=>el.value=value', reference)
        page.add_script_tag(path=str(ROOT/'assets/js/workbench.js'))
        page.locator('#orchestrator-reference-file').set_input_files(str(FIXTURES/'reference.json'))
        page.wait_for_function("document.getElementById('orchestrator-reference').value.length > 0")
        assert json.loads(page.locator('#orchestrator-reference').input_value()) == json.loads(reference)
        print('PASS: choose configuration capture file')
        page.locator('#orchestrator-target').evaluate('''(el,text)=>{
            const dt = new DataTransfer();
            dt.items.add(new File([text], 'target.json', {type:'application/json'}));
            el.dispatchEvent(new DragEvent('drop', {dataTransfer:dt, bubbles:true, cancelable:true}));
        }''', target)
        page.wait_for_function("document.getElementById('orchestrator-target').value.length > 0")
        assert json.loads(page.locator('#orchestrator-target').input_value()) == json.loads(target)
        print('PASS: drop peer configuration capture')
        page.locator('#orchestrator-reference-file').set_input_files({'name':'bad.json','mimeType':'application/json','buffer':b'not JSON'})
        page.wait_for_function("document.getElementById('orchestrator-file-status').textContent.includes('Invalid JSON')")
        assert json.loads(page.locator('#orchestrator-reference').input_value()) == json.loads(reference)
        print('PASS: malformed file does not replace configuration capture')
        page.locator('#orchestrator-reference-file').set_input_files({'name':'large.json','mimeType':'application/json','buffer':b' '* (2*1024*1024+1)})
        page.wait_for_function("document.getElementById('orchestrator-file-status').textContent.includes('2 MB')")
        print('PASS: oversized file rejected')
        with page.expect_download() as dl:
            page.locator('#orchestrator-download').click()
        downloaded = dl.value
        assert downloaded.suggested_filename.endswith('.json')
        assert json.loads(Path(downloaded.path()).read_text()) == json.loads(reference)
        print('PASS: export downloads exact configuration capture content')
        browser.close()
if __name__=='__main__':
    main()
