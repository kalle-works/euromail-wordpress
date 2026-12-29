'use strict';

/**
 * Minimal stand-in for the euromail.dev API, used by the plugin's e2e
 * tests. No dependencies beyond Node's own http/crypto modules.
 *
 * Endpoints:
 *   GET  /v1/account  -> 200 with account info when Authorization matches
 *                        the full-access test key, 403 for scoped keys or
 *                        401 with an error envelope otherwise.
 *   POST /v1/emails    -> 202 with a queued send, unless a failure mode was
 *                        armed via POST /_mode.
 *   GET  /v1/emails/:id -> 200 with an email the receiving server accepted,
 *                        in the service's own {email, events} shape.
 *   GET|POST /v1/webhooks, DELETE /v1/webhooks/:id, POST /v1/webhooks/:id/test
 *                        -> webhooks kept in memory. A test sends a signed
 *                        event to the webhook's URL.
 *   GET  /_requests    -> every POST /v1/emails body received so far, for
 *                        test assertions.
 *   POST /_mode         -> { "status": 200 | 429 | 500 } arms the next
 *                        POST /v1/emails responses to fail that way.
 */

const http = require( 'http' );
const crypto = require( 'crypto' );

const PORT = process.env.EUROMAIL_MOCK_PORT || 8825;
const VALID_KEY = 'em_live_e2etest';
const SEND_ONLY_KEY = 'em_live_sendonly';
const READ_ONLY_KEY = 'em_live_readonly';

const state = {
	mode: 200,
	requests: [],
	webhooks: [],
};

function readBody( req ) {
	return new Promise( ( resolve, reject ) => {
		let raw = '';
		req.on( 'data', ( chunk ) => {
			raw += chunk;
		} );
		req.on( 'end', () => {
			if ( '' === raw ) {
				resolve( {} );
				return;
			}
			try {
				resolve( JSON.parse( raw ) );
			} catch ( error ) {
				reject( error );
			}
		} );
		req.on( 'error', reject );
	} );
}

function sendJson( res, statusCode, payload, extraHeaders ) {
	const headers = Object.assign( { 'Content-Type': 'application/json' }, extraHeaders || {} );
	res.writeHead( statusCode, headers );
	res.end( JSON.stringify( payload ) );
}

function errorEnvelope( code, message ) {
	return { error: { code: code, message: message } };
}

function scopeError( scope ) {
	return { error: { type: 'permission_error', code: 'INSUFFICIENT_SCOPE', message: `Missing required scope: ${ scope }` } };
}

function handleAccount( req, res ) {
	const authHeader = req.headers.authorization || '';
	if ( [ `Bearer ${ SEND_ONLY_KEY }`, `Bearer ${ READ_ONLY_KEY }` ].includes( authHeader ) ) {
		sendJson( res, 403, scopeError( 'full access' ) );
		return;
	}

	const matches = authHeader === `Bearer ${ VALID_KEY }`;

	if ( ! matches ) {
		sendJson( res, 401, errorEnvelope( 'unauthorized', 'Invalid API key' ) );
		return;
	}

	sendJson( res, 200, { data: { email: 'test@example.com', plan: 'test' } } );
}

async function handleSendEmail( req, res ) {
	let body;
	try {
		body = await readBody( req );
	} catch ( error ) {
		sendJson( res, 400, errorEnvelope( 'invalid_json', 'Request body was not valid JSON' ) );
		return;
	}

	state.requests.push( {
		headers: req.headers,
		body: body,
		receivedAt: new Date().toISOString(),
	} );

	if ( req.headers.authorization === `Bearer ${ READ_ONLY_KEY }` ) {
		sendJson( res, 403, scopeError( 'emails:send' ) );
		return;
	}

	if ( 429 === state.mode ) {
		sendJson( res, 429, errorEnvelope( 'rate_limited', 'Too many requests' ), { 'retry-after': '2' } );
		return;
	}

	if ( 500 === state.mode ) {
		sendJson( res, 500, errorEnvelope( 'server_error', 'Internal server error' ) );
		return;
	}

	// Like the service: one accepted email per To recipient, as a list when
	// there are several and as a single object otherwise.
	const accept = ( to ) => ( {
		id: crypto.randomUUID(),
		message_id: `mock-${ crypto.randomUUID() }`,
		status: 'queued',
		to: to,
	} );
	const recipients = [].concat( body.to );
	sendJson( res, 202, { data: recipients.length > 1 ? recipients.map( accept ) : accept( recipients[ 0 ] ) } );
}

function handleGetRequests( req, res ) {
	sendJson( res, 200, { requests: state.requests } );
}

function handleGetEmail( req, res, id ) {
	sendJson( res, 200, {
		data: {
			email: {
				id: id,
				message_id: `mock-${ id }`,
				status: 'sent',
				smtp_response: '250 2.0.0 OK mock',
			},
			events: [
				{ event_type: 'sent', created_at: '2026-01-01T00:00:00Z' },
			],
		},
	} );
}

async function handleWebhooks( req, res, id, action ) {
	if ( 'GET' === req.method ) {
		const data = state.webhooks.map( ( { secret, ...webhook } ) => webhook );
		sendJson( res, 200, { data: data, pagination: { page: 1, per_page: 100, total: data.length, total_pages: 1 } } );
		return;
	}

	if ( 'DELETE' === req.method ) {
		state.webhooks = state.webhooks.filter( ( webhook ) => webhook.id !== id );
		res.writeHead( 204 );
		res.end();
		return;
	}

	if ( 'test' === action ) {
		const webhook = state.webhooks.find( ( candidate ) => candidate.id === id );
		const body = JSON.stringify( { event: 'test', webhook_id: id, timestamp: new Date().toISOString() } );
		const time = Math.floor( Date.now() / 1000 );
		const signature = crypto.createHmac( 'sha256', webhook.secret ).update( `${ time }.${ body }` ).digest( 'hex' );
		sendJson( res, 202, { data: { message: 'queued' } } );
		fetch( webhook.url, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-Euromail-Signature': `t=${ time },v1=${ signature }` },
			body: body,
		} ).catch( () => {} );
		return;
	}

	const webhook = { ...( await readBody( req ) ), id: crypto.randomUUID(), secret: crypto.randomBytes( 32 ).toString( 'hex' ), is_active: true };
	state.webhooks.push( webhook );
	sendJson( res, 201, { data: webhook } );
}

async function handleSetMode( req, res ) {
	let body;
	try {
		body = await readBody( req );
	} catch ( error ) {
		sendJson( res, 400, errorEnvelope( 'invalid_json', 'Request body was not valid JSON' ) );
		return;
	}

	const status = parseInt( body.status, 10 );

	if ( ! [ 200, 429, 500 ].includes( status ) ) {
		sendJson( res, 400, errorEnvelope( 'invalid_mode', 'status must be 200, 429 or 500' ) );
		return;
	}

	state.mode = status;
	sendJson( res, 200, { mode: state.mode } );
}

const server = http.createServer( ( req, res ) => {
	const url = new URL( req.url, `http://${ req.headers.host }` );

	if ( 'GET' === req.method && '/v1/account' === url.pathname ) {
		handleAccount( req, res );
		return;
	}

	if ( 'POST' === req.method && '/v1/emails' === url.pathname ) {
		handleSendEmail( req, res );
		return;
	}

	if ( 'GET' === req.method && url.pathname.startsWith( '/v1/emails/' ) ) {
		handleGetEmail( req, res, decodeURIComponent( url.pathname.slice( '/v1/emails/'.length ) ) );
		return;
	}

	const webhookPath = url.pathname.match( /^\/v1\/webhooks(?:\/([^/]+)(?:\/(test))?)?$/ );
	if ( webhookPath ) {
		handleWebhooks( req, res, webhookPath[ 1 ], webhookPath[ 2 ] );
		return;
	}

	if ( 'GET' === req.method && '/_requests' === url.pathname ) {
		handleGetRequests( req, res );
		return;
	}

	if ( 'POST' === req.method && '/_mode' === url.pathname ) {
		handleSetMode( req, res );
		return;
	}

	if ( 'POST' === req.method && '/_reset' === url.pathname ) {
		state.mode = 200;
		state.requests = [];
		state.webhooks = [];
		sendJson( res, 200, { reset: true } );
		return;
	}

	sendJson( res, 404, errorEnvelope( 'not_found', 'No such route' ) );
} );

if ( require.main === module ) {
	server.listen( PORT, () => {
		// eslint-disable-next-line no-console
		console.log( `Euromail mock API listening on port ${ PORT }` );
	} );
}

module.exports = server;
