"""MCP tools for the project's Laravel and WordPress content APIs."""
from typing import Annotated, Any, Literal

from mcp.types import ToolAnnotations
from pydantic import Field

Resource = Literal['laravel_posts', 'laravel_users', 'posts', 'pages', 'books', 'categories', 'tags', 'book_categories', 'comments', 'media', 'wordpress_users']
Identifier = Annotated[int, Field(ge=1)]

RESOURCES = {
    'laravel_posts': ('posts', 'Articoli nell’archivio Laravel', True),
    'laravel_users': ('users', 'Profili Laravel, modifica del nome', False),
    'posts': ('posts', 'Articoli del blog WordPress', True),
    'pages': ('pages', 'Pagine WordPress', True),
    'books': ('portfolio_book', 'Libri e dettagli di lettura', True),
    'categories': ('categories', 'Categorie del blog', True),
    'tags': ('tags', 'Tag del blog', True),
    'book_categories': ('book_category', 'Categorie dei libri', True),
    'comments': ('comments', 'Commenti e stato di moderazione', False),
    'media': ('media', 'Metadati dei media WordPress esistenti', False),
    'wordpress_users': ('users', 'Profili WordPress, modifica del nome e della descrizione', False),
}

FIELDS = {
    'laravel_posts': 'slug, title, content, date e tags obbligatori. Opzionali description, draft, cover, featured, featured_rank',
    'laravel_users': 'name',
    'posts': 'title, content, excerpt, slug, status, date, categories, tags, featured_media, sticky, meta',
    'pages': 'title, content, excerpt, slug, status, date, parent, featured_media, menu_order',
    'books': 'title, content, slug, status, date, book_category, meta (book_author, book_url, book_status, book_recommended, book_series, book_series_order)',
    'categories': 'name, slug, description, parent',
    'tags': 'name, slug, description',
    'book_categories': 'name, slug, description, parent',
    'comments': 'content, status',
    'media': 'title, description, caption, alt_text, post',
    'wordpress_users': 'name, description, first_name, last_name',
}


def register_site_tools(server, request, laravel_url, wordpress_url):
    read_only = ToolAnnotations(readOnlyHint=True, destructiveHint=False, idempotentHint=True, openWorldHint=False)
    write = ToolAnnotations(readOnlyHint=False, destructiveHint=True, idempotentHint=False, openWorldHint=False)

    async def resource_request(resource, method, record_id=None, payload=None, page=1, search=''):
        endpoint = RESOURCES[resource][0]
        if record_id is not None:
            endpoint += f'/{record_id}'
        if resource.startswith('laravel_'):
            if search:
                raise ValueError('La ricerca testuale è disponibile per le risorse WordPress.')
            return await request(laravel_url + '/mcp/' + endpoint, method=method, payload=payload, query={'page': page} if method == 'GET' and record_id is None else None, mutation=method != 'GET')
        query = {'rest_route': '/portfolio-mcp/v1/' + endpoint}
        if method == 'GET' and record_id is None:
            query.update(page=page, search=search)
        return await request(wordpress_url + '/', method='GET' if method == 'GET' else 'POST', payload=payload, query=query, mutation=method != 'GET')

    @server.tool(annotations=read_only)
    def site_resources() -> dict[str, Any]:
        """Elenca le risorse Laravel e WordPress, i campi modificabili e quali supportano la creazione."""
        return {'resources': {name: {'description': description, 'supports_create': creatable, 'fields': FIELDS[name]} for name, (_, description, creatable) in RESOURCES.items()}}

    @server.tool(annotations=read_only)
    async def site_list(resource: Resource, page: Annotated[int, Field(ge=1)] = 1, search: Annotated[str, Field(max_length=200)] = '') -> dict[str, Any]:
        """Elenca una pagina di record. La ricerca testuale è disponibile per WordPress."""
        result = await resource_request(resource, 'GET', page=page, search=search)
        if isinstance(result, list):
            return {'records': result, 'next_page': page + 1 if len(result) == 20 else None}
        return result

    @server.tool(annotations=read_only)
    async def site_get(resource: Resource, record_id: Identifier) -> dict[str, Any]:
        """Legge un record del sito per ID."""
        return await resource_request(resource, 'GET', record_id)

    @server.tool(annotations=write)
    async def site_create(resource: Resource, fields: dict[str, Any]) -> dict[str, Any]:
        """Crea un record con i campi REST della risorsa. Per articoli, pagine e libri usa status=draft per una bozza WordPress o draft=true per Laravel."""
        if not RESOURCES[resource][2]:
            raise ValueError('Questa risorsa non permette la creazione tramite MCP.')
        return await resource_request(resource, 'POST', payload=fields)

    @server.tool(annotations=write)
    async def site_update(resource: Resource, record_id: Identifier, fields: dict[str, Any]) -> dict[str, Any]:
        """Modifica un record. Per gli articoli Laravel invia l’intero documento. Per WordPress invia solo i campi da modificare."""
        return await resource_request(resource, 'PUT', record_id, fields)
