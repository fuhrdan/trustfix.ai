#!/usr/bin/env python3
"""Dependency-free M3 reference client. Default command is read-only."""
import argparse
import json
import os
import sys
import urllib.error
import urllib.parse
import urllib.request

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

def call(path, method='GET', body=None):
    base = os.environ.get('TRUSTFIX_API_BASE', '').rstrip('/')
    token = os.environ.get('TRUSTFIX_API_TOKEN', '')
    parsed = urllib.parse.urlsplit(base)
    if (parsed.scheme != 'https' or not parsed.hostname or parsed.username or
            parsed.password or parsed.query or parsed.fragment or
            parsed.path != '/api/partner/v2' or parsed.port not in (None,443)):
        raise ValueError('Set TRUSTFIX_API_BASE to a trusted HTTPS /api/partner/v2 endpoint.')
    if not token.startswith('tfp_'):
        raise ValueError('Set TRUSTFIX_API_TOKEN securely in your local environment.')
    headers={'Accept':'application/json','Authorization':'Bearer '+token}
    encoded=None
    if body is not None:
        headers['Content-Type']='application/json'
        encoded=json.dumps(body).encode('utf-8')
    req=urllib.request.Request(base+path,data=encoded,headers=headers,method=method)
    opener=urllib.request.build_opener(NoRedirect())
    with opener.open(req,timeout=15) as response:
        return json.loads(response.read(1048577))

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action',nargs='?',default='capabilities',
                        choices=['capabilities','services','list','show','appointments','events','intents','create','request-time'])
    parser.add_argument('--id',help='External request ID for show/appointments/events/intents/request-time.')
    parser.add_argument('--body',help='JSON file for explicit write commands; reuse same external ID/body when retrying.')
    args=parser.parse_args()
    path='/service-requests'
    if args.action in ('show','appointments','events','intents','request-time'):
        if not args.id: parser.error('--id is required')
        path+='/'+urllib.parse.quote(args.id,safe='')
    if args.action in ('appointments','events'): path+='/'+args.action
    if args.action in ('intents','request-time'): path+='/appointment-intents'
    if args.action in ('capabilities','services'): path='/'+args.action
    try:
        if args.action in ('create','request-time'):
            if not args.body: parser.error('--body JSON file is required for a write')
            with open(args.body,encoding='utf-8') as f: body=json.load(f)
            result=call(path,'POST',body)
        else:
            result=call(path)
        print(json.dumps(result,indent=2))
    except urllib.error.HTTPError as e:
        print('TrustFix HTTP {}. Inspect the documented response code. No automatic write retry.'.format(e.code),file=sys.stderr)
        return 1
    except (OSError,ValueError) as e:
        # Avoid logging credentials or request body. Preserve external ID for retries.
        print('TrustFix client configuration, input or connection error. Retry with identical write reference.',file=sys.stderr)
        return 1
    return 0

if __name__=='__main__':
    sys.exit(main())
