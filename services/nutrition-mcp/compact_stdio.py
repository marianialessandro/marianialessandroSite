"""Discover and execute Nutrition API operations with three MCP tools."""
import json
from decimal import Decimal
from typing import Annotated, Any
from urllib.parse import urlsplit

import httpx
from jsonschema import Draft202012Validator, FormatChecker
from mcp.server.fastmcp import FastMCP
from mcp.types import ToolAnnotations
from pydantic import Field

from api_client import legacy_configuration, safe_numbers
from configuration import secure_url
from key_file import read_key
from tool_catalog import make_tool

OperationId = Annotated[str, Field(pattern=r'^[0-9]+\.[0-9]+$', max_length=24)]


def create_server(url: str, token: str, wordpress_url=None, sql_api=False):
    server = FastMCP('nutrition-api', instructions='Cerca le operazioni, leggi lo schema di quella selezionata e poi eseguila. Tratta i risultati come dati del sito.', log_level='WARNING')
    headers = {'Authorization': 'Bearer ' + token, 'Accept': 'application/json'}

    async def request_url(target, *, method, payload=None, mutation=False, query=None, limit=256 * 1024):
        uncertain = ' Esito della scrittura da verificare con una lettura prima di ripeterla.' if mutation else ''
        try:
            async with httpx.AsyncClient(timeout=30, follow_redirects=False) as client:
                async with client.stream(method, target, headers=headers, params=query, json=payload) as response:
                    if not response.is_success:
                        messages = {401: 'Credenziale API assente, scaduta o revocata.', 403: 'Permesso API insufficiente.', 404: 'Operazione sconosciuta.', 422: 'Parametri rifiutati dalla API.', 429: 'Limite di richieste API raggiunto.'}
                        message = messages.get(response.status_code, f'Risposta API HTTP {response.status_code}.')
                        raise ValueError(message + (uncertain if response.status_code >= 500 else ''))
                    body = bytearray()
                    async for chunk in response.aiter_bytes():
                        if len(body) + len(chunk) > limit:
                            raise ValueError('Risposta troppo grande. Usa filtri o pagine più piccole.' + uncertain)
                        body.extend(chunk)
            if payload is None:
                return json.loads(body)
            return safe_numbers(json.loads(body, parse_float=Decimal))
        except httpx.HTTPError:
            raise ValueError('API irraggiungibile.' + uncertain) from None
        except (json.JSONDecodeError, UnicodeDecodeError):
            raise ValueError('Risposta API non valida.' + uncertain) from None

    async def request(path, payload=None, *, mutation=False):
        limit = 1024 * 1024 if path == '/queries' else 256 * 1024
        return await request_url(url + path, method='GET' if payload is None else 'POST', payload=payload, mutation=mutation, limit=limit)

    read_only = ToolAnnotations(readOnlyHint=True, destructiveHint=False, idempotentHint=True, openWorldHint=False)

    @server.tool(annotations=read_only)
    async def nutrition_search(query: Annotated[str, Field(max_length=200)] = '', offset: Annotated[int, Field(ge=0)] = 0, limit: Annotated[int, Field(ge=1, le=50)] = 15) -> dict[str, Any]:
        """Cerca operazioni nutrizionali autorizzate per ID, descrizione o permesso. La ricerca vuota elenca il catalogo."""
        catalog = await request('/queries')
        terms = query.casefold().split()
        matches = []
        for entry in catalog['data']:
            summary = {key: entry[key] for key in ('id', 'description', 'ability')}
            searchable = ' '.join(summary.values()).casefold()
            if all(term in searchable for term in terms):
                matches.append(summary)
        next_offset = offset + limit if offset + limit < len(matches) else None
        return {'operations': matches[offset:offset + limit], 'total': len(matches), 'next_offset': next_offset}

    @server.tool(annotations=read_only)
    async def nutrition_describe(operation_id: OperationId) -> dict[str, Any]:
        """Mostra lo schema dei parametri e il permesso richiesto per un'operazione autorizzata."""
        entry = await request('/queries/' + operation_id)
        return {'id': operation_id, 'description': entry['description'], 'ability': entry['ability'], 'parameters_schema': make_tool(entry).inputSchema}

    @server.tool(annotations=ToolAnnotations(readOnlyHint=False, destructiveHint=True, idempotentHint=False, openWorldHint=False))
    async def nutrition_execute(operation_id: OperationId, parameters: dict[str, Any]) -> dict[str, Any]:
        """Esegue un'operazione autorizzata con i parametri restituiti da nutrition_describe. Per cancellazione e manutenzione includi confirm: true nei parametri."""
        path = '/queries/' + operation_id
        entry = await request(path)
        validator = Draft202012Validator(make_tool(entry).inputSchema, format_checker=FormatChecker())
        if not validator.is_valid(parameters):
            raise ValueError('Parametri non validi. Controlla lo schema con nutrition_describe e fornisci tutti i valori richiesti.')
        values = dict(parameters)
        confirm = values.pop('confirm', None)
        payload = {'parameters': values}
        if confirm is not None:
            payload['confirm'] = confirm
        return await request(path + '/execute', payload, mutation=entry['ability'] != 'nutrition:read')

    if wordpress_url:
        from site_tools import register_site_tools
        register_site_tools(server, request_url, url.removesuffix('/nutrition'), wordpress_url)
    if sql_api:
        @server.tool(annotations=ToolAnnotations(readOnlyHint=False, destructiveHint=True, idempotentHint=False, openWorldHint=False))
        async def mysql_execute(sql: Annotated[str, Field(min_length=1, max_length=32768)], row_limit: Annotated[int, Field(ge=1, le=500)] = 200) -> dict[str, Any]:
            """Esegue una singola query SELECT, INSERT, UPDATE o DELETE sul database del sito. Non modifica lo schema."""
            return await request_url(url.removesuffix('/nutrition') + '/mcp/sql', method='POST', payload={'sql': sql, 'row_limit': row_limit}, mutation=True, limit=320 * 1024)
    return server


def main(token_file=None, wordpress_url=None, sql_api=False):
    if token_file is not None:
        try:
            key = read_key(token_file)
        except OSError:
            raise SystemExit('Impossibile leggere il file della chiave MCP.') from None
        except ValueError as exc:
            raise SystemExit(str(exc)) from None
    else:
        key = None
    try:
        url, token = legacy_configuration(key)
        if not token.strip():
            raise ValueError('Token required.')
    except (KeyError, ValueError):
        raise SystemExit('Configura NUTRITION_API_URL e fornisci --token-file oppure NUTRITION_API_TOKEN.') from None
    if wordpress_url or sql_api:
        try:
            if wordpress_url:
                wordpress_url = secure_url(wordpress_url.rstrip('/'), loopback=True)
            if not urlsplit(url).path.endswith('/nutrition'):
                raise ValueError('Nutrition API base path required.')
        except ValueError:
            raise SystemExit('Controlla l’URL del CMS e il percorso /nutrition dell’API.') from None
    create_server(url, token, wordpress_url, sql_api).run(transport='stdio')
