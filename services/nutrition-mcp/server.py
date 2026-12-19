"""Nutrition MCP: backwards-compatible stdio or authenticated Streamable HTTP."""
import argparse
import asyncio
import logging
from pathlib import Path


def parser():
    result = argparse.ArgumentParser(description=__doc__)
    result.add_argument('--transport', choices=['stdio', 'streamable-http'], default='stdio', help='Transport (default: stdio with NUTRITION_API_URL/NUTRITION_API_TOKEN).')
    result.add_argument('--host', default='127.0.0.1', help='HTTP bind address (default: 127.0.0.1).')
    result.add_argument('--port', type=int, default=8000, help='HTTP bind port (default: 8000).')
    result.add_argument('--compact-tools', action='store_true', help='Use search, describe and execute tools over stdio with the Nutrition API token.')
    keys = result.add_mutually_exclusive_group()
    keys.add_argument('--generate-key', type=Path, metavar='FILE', help='Write a new private key to FILE and print only its server-side SHA-256 configuration.')
    keys.add_argument('--token-file', type=Path, metavar='FILE', help='Read a private MCP key from FILE in compact stdio mode.')
    result.add_argument('--wordpress-url', metavar='URL', help='Add Laravel and WordPress content tools for the configured CMS URL. Requires --compact-tools and --token-file.')
    result.add_argument('--sql-api', action='store_true', help='Add the authenticated site SQL tool for data queries. Requires --compact-tools and --token-file.')
    return result


def main(argv=None):
    cli = parser()
    args = cli.parse_args(argv)
    if args.generate_key:
        from key_file import generate_key
        try:
            digest = generate_key(args.generate_key.expanduser())
        except FileExistsError:
            cli.error('Key file already exists.')
        except OSError:
            cli.error('Cannot create the key file.')
        print(f'NUTRITION_MCP_KEY_SHA256={digest}')
        return
    if args.compact_tools and args.transport != 'stdio':
        cli.error('--compact-tools requires --transport stdio.')
    if args.token_file and not args.compact_tools:
        cli.error('--token-file requires --compact-tools.')
    if args.wordpress_url and not args.token_file:
        cli.error('--wordpress-url requires --token-file.')
    if args.sql_api and not args.token_file:
        cli.error('--sql-api requires --token-file.')
    if args.transport == 'stdio':
        if args.compact_tools:
            from compact_stdio import main as run_compact
            run_compact(args.token_file.expanduser() if args.token_file else None, args.wordpress_url, args.sql_api)
        else:
            from legacy_stdio import main as run_stdio
            asyncio.run(run_stdio())
    else:
        import uvicorn
        from configuration import Settings
        from http_app import create_app
        logging.basicConfig(level=logging.WARNING)
        logging.getLogger('nutrition.audit').setLevel(logging.INFO)
        try:
            app = create_app(Settings.from_env())
        except (KeyError, ValueError):
            raise SystemExit('Invalid or incomplete MCP configuration; see .env.example.') from None
        uvicorn.run(app, host=args.host, port=args.port, access_log=False, proxy_headers=False, log_level='warning')


if __name__ == '__main__':
    main()
