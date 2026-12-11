"""Tiny client for a WordPress site's Elementor MCP endpoint.
Reads WP_URL, WP_USER, WP_APP_PASSWORD from the environment. Never hardcode credentials."""
import base64, json, os, time, urllib.error, urllib.request
URL = os.environ['WP_URL'].rstrip('/') + '/wp-json/mcp/mcp-adapter-default-server'
AUTH = 'Basic ' + base64.b64encode(f"{os.environ['WP_USER']}:{os.environ['WP_APP_PASSWORD'].replace(' ', '')}".encode()).decode()
_sid = None
_ver = None  # negotiated protocol version, sent as MCP-Protocol-Version after initialize
_ua = None  # None = normal mode (Python's default User-Agent); set after a CDN block
BROWSER_UA = 'Mozilla/5.0 (compatible; wpmcp/1.0)'
def rpc(body):
    """Normal mode first. If the host answers 403 with no body from its CDN edge (e.g. Hostinger 'hcdn'),
    retry once with a browser style User-Agent and keep using it for the rest of the session."""
    global _sid, _ua
    h = {'Authorization': AUTH, 'Content-Type': 'application/json', 'Accept': 'application/json, text/event-stream'}
    if _ua: h['User-Agent'] = _ua
    if _sid: h['Mcp-Session-Id'] = _sid
    if _ver: h['MCP-Protocol-Version'] = _ver
    req = urllib.request.Request(URL, data=json.dumps(body).encode(), headers=h, method='POST')
    try:
        with urllib.request.urlopen(req, timeout=180) as r:
            _sid = r.headers.get('Mcp-Session-Id') or _sid
            t = r.read().decode()
    except urllib.error.HTTPError as e:
        cdn_block = e.code == 403 and not e.read().strip() and 'cdn' in (e.headers.get('Server') or '').lower()
        if _ua or not cdn_block: raise
        print('wpmcp: CDN blocked normal mode (403), retrying with a browser User-Agent')
        _ua = BROWSER_UA
        return rpc(body)
    return json.loads(t) if t.strip() else {}
def init():
    global _sid, _ver
    _sid = _ver = None
    r = rpc({"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"wpmcp","version":"1"}}})
    _ver = r.get('result', {}).get('protocolVersion', '2025-06-18')
    rpc({"jsonrpc":"2.0","method":"notifications/initialized"})
def tool(name, args):
    for i in range(3):
        try:
            r = rpc({"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":name,"arguments":args}})
            if 'result' in r or 'error' in r: break
        except Exception: pass
        time.sleep(3); init()
    if 'error' in r: return {'_rpc_error': r['error']}
    res = r['result']
    out = res.get('structuredContent')
    if out is None:
        t = res['content'][0]['text']
        try: out = json.loads(t)
        except Exception: out = t
    return {'_is_error': out} if res.get('isError') else out
def ability(name, params):
    return tool('mcp-adapter-execute-ability', {"ability_name": name, "parameters": params})
