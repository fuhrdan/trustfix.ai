#!/usr/bin/env python3
"""GET-only live HTTP checks; no account login or tokens printed."""
import argparse
import getpass
from html.parser import HTMLParser
import sys
import urllib.request
import urllib.error
import xml.etree.ElementTree as ET

BASE = {'staging':'https://trustfix.lakehousesoftware.com/', 'production':'https://trustfixhome.com/'}

class Page(HTMLParser):
    def __init__(self):
        super().__init__()
        self.csrf = False
        self.in_post = False
        self.title = False
        self.title_text = ''
    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == 'form':
            self.in_post = a.get('method','get').lower() == 'post'
        if self.in_post and tag == 'input' and a.get('type') == 'hidden' and a.get('name') == 'csrf_token' and a.get('value'):
            self.csrf = True
        if tag == 'title':
            self.title = True
    def handle_endtag(self, tag):
        if tag == 'title':
            self.title = False
        if tag == 'form':
            self.in_post = False
    def handle_data(self, data):
        if self.title:
            self.title_text += data

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--profile', choices=BASE, required=True)
    parser.add_argument('--auth', action='store_true')
    args = parser.parse_args()
    base = BASE[args.profile]
    if args.auth and args.profile != 'staging':
        parser.error('Basic Auth is supported only for staging')
    class Redirect(urllib.request.HTTPRedirectHandler):
        def redirect_request(self, req, fp, code, msg, headers, newurl):
            if not newurl.startswith(base):
                raise RuntimeError('Unexpected cross-origin redirect')
            return super().redirect_request(req, fp, code, msg, headers, newurl)
    handlers = [Redirect()]
    if args.auth:
        manager = urllib.request.HTTPPasswordMgrWithDefaultRealm()
        manager.add_password(None, base, input('Staging HTTP user: '), getpass.getpass('Staging HTTP password: '))
        handlers.append(urllib.request.HTTPBasicAuthHandler(manager))
    opener = urllib.request.build_opener(*handlers)
    def fetch(path):
        request = urllib.request.Request(base+path,headers={'User-Agent':'TrustFix-M6-http-audit/0.6.0','Cache-Control':'no-cache'})
        with opener.open(request,timeout=20) as res:
            body=res.read(2*1024*1024+1)
            if res.status != 200 or len(body)>2*1024*1024:
                raise RuntimeError('Unexpected status or size')
            if res.geturl() != base+path and not (path == '' and res.geturl() == base+'index.php'):
                raise RuntimeError('Unexpected final URL')
            return res.headers.get_content_type(), body

    failures=0
    for name in ('','login.php','register.php','robots.txt','sitemap.xml'):
        try:
            mime,body=fetch(name)
            if name == 'robots.txt':
                ok = mime == 'text/plain' and b'User-agent:' in body
                if args.profile == 'staging':
                    ok = ok and body.decode('utf-8').strip() == 'User-agent: *\nDisallow: /'
            elif name == 'sitemap.xml':
                root = ET.fromstring(body)
                ns = '{http://www.sitemaps.org/schemas/sitemap/0.9}'
                ok = mime in ('application/xml','text/xml') and root.tag == ns+'urlset'
                if args.profile == 'staging':
                    ok = ok and len(root) == 0
                else:
                    locations = root.findall(ns+'url/'+ns+'loc')
                    ok = ok and bool(locations) and all((x.text or '').startswith(base) for x in locations)
            else:
                p=Page()
                p.feed(body.decode('utf-8',errors='replace'))
                ok = mime == 'text/html' and (('Home repair, made simpler' in p.title_text) if not name else p.csrf)
            if not ok:
                raise RuntimeError('Response does not match expected content')
            print('PASS: '+(name or 'homepage'))
        except (RuntimeError, urllib.error.URLError, ET.ParseError, UnicodeError, OSError):
            failures+=1
            print('FAIL: '+(name or 'homepage')+' (unexpected HTTP response, redirect, or content)')
    print('GET-only checks complete: {} failures. No POST or credential transmission to the app.'.format(failures))
    return 1 if failures else 0

if __name__=='__main__':
    sys.exit(main())
