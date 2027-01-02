"""Use two local origins and deliberately stop the web server's responses."""
import os
import sys
import threading
from http.server import ThreadingHTTPServer
from pathlib import Path

from playwright.sync_api import Error, sync_playwright

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'contracts'))
from phase10_wp12_capacity import Assets


class Shop(Assets):
    def do_GET(self):
        if self.path == '/api/v1/health/live' and not self.server.disconnected:
            self.send_response(200)
            self.send_header('Content-Type', 'application/json')
            self.end_headers()
            self.wfile.write(b'{"success":true,"data":{"status":"ok"}}')
            return
        if self.path == '/' and self.server.denied:
            self.send_error(403)
            return
        super().do_GET()


with ThreadingHTTPServer(('127.0.0.1', 0), Shop) as server, sync_playwright() as p:
    threading.Thread(target=server.serve_forever, daemon=True).start()
    browser = p.chromium.launch(executable_path=os.getenv('CHROMIUM'))
    context = browser.new_context(viewport={'width': 340, 'height': 640})
    for host in ['127.0.0.1', 'localhost']:
        server.denied = server.disconnected = False
        url = f'http://{host}:{server.server_port}'
        page = context.new_page()
        page.goto(url)
        errors = []
        page.on('pageerror', lambda exc: errors.append(str(exc)))
        page.add_script_tag(url='/assets/vendor/vue/vue.runtime.global.prod.js')
        page.evaluate("""async () => {
            const { WorkspaceShell } = await import('/assets/js/components/ui/workspace-shell.js');
            const root = document.createElement('div');
            document.body.append(root);
            const navigation = { message:Vue.ref(''), pending:Vue.ref(null) };
            Vue.createApp(WorkspaceShell, {title:'Test', area:location.hostname==='localhost'?'Shop':'Admin',
                navigation}).mount(root);
            window.hint = false;
            Object.defineProperty(navigator, 'onLine', {get: () => hint});
            window.link = await import('/assets/js/shared/connectivity.js');
            link.startConnectivity();
            window.change = async online => {
                window.hint = online;
                window.dispatchEvent(new Event(online ? 'online' : 'offline'));
                return link.checkBackend();
            };
            await link.checkBackend();
        }""")
        assert page.evaluate('change(false)')
        assert page.evaluate('!navigator.onLine && link.backendOnline()')
        server.disconnected = True
        assert not page.evaluate('change(true)')
        assert page.evaluate('navigator.onLine && !link.backendOnline()')
        retry = page.get_by_role('button', name='Check connection')
        retry.wait_for(timeout=3000)
        server.disconnected = False
        # No network event on an Apache restart. The first timed retry must recover.
        page.wait_for_function('link.backendOnline()', timeout=9000)
        assert not retry.count()
        assert page.evaluate('change(false)')
        assert not errors, errors
        assert page.evaluate("localStorage.getItem('test-origin')") is None
        page.evaluate("""async()=>{
            localStorage.setItem('test-origin', location.origin);
            await navigator.serviceWorker.register('/service-worker.js');
            await navigator.serviceWorker.ready;
        }""")
        page.reload()
        server.denied = True
        assert page.reload().status == 403
        server.denied = False
        server.disconnected = True
        page.close()
        page = context.new_page()
        page.goto(url + '/#sales')
        assert page.locator('h1').inner_text() == 'Your shop is locked'
        assert page.evaluate('document.body.scrollWidth<=innerWidth')
        assert page.evaluate("""async()=>{
            const names=await caches.keys();
            const keys=await (await caches.open(names[0])).keys();
            return names.length===1 && keys.length>0 && keys.every(request=>{
                const u=new URL(request.url);
                return u.origin===location.origin && u.pathname.startsWith('/assets/') && !u.search;
            });
        }""")
        for path in ['/login', '/platform-admin', '/api/v1/shop/context', '/?code=private']:
            tab = context.new_page()
            try:
                tab.goto(url + path, timeout=4000)
            except Error as error:
                assert 'net::ERR_' in str(error)
            else:
                raise AssertionError('Unexpected offline response for ' + path)
            finally:
                tab.close()
        server.disconnected = False
        page.evaluate("window.dispatchEvent(new Event('offline'))")
        page.get_by_text('Connection is back. Open your shop').wait_for(timeout=9000)
        assert page.locator('h1').inner_text() == 'Your shop is locked'
        page.close()
        print(host, 'PASS browser hints, backend outage, timed recovery, locked startup, origin isolation, private route bypass and 403')
    browser.close()
