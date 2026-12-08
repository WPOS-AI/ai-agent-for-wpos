/**
 * WPOS block schema capture (EWB #668, spec §4.3.1).
 *
 * Runs in the block editor for administrators while the stored snapshot is missing or stale
 * (Gutenberg\BlockSchemaCapture). Reads wp.blocks.getBlockTypes() — the types the editor really uses,
 * after JavaScript registrations, the client-wins merge with server definitions and the
 * blocks.registerBlockType filters — and posts a bounded copy to the plugin. It changes nothing in the
 * editor and makes one request.
 */
( function () {
	'use strict';

	var config = window.wposBlockSchemaCapture;
	if ( ! config || ! window.wp || ! wp.blocks || ! wp.apiFetch || ! wp.domReady ) {
		return;
	}

	var MAX_DEFAULT = 1024;
	var MAX_SAMPLE = 4096;
	var MAX_CHILD_SAMPLES = 10;

	function json( value, max ) {
		try {
			var s = JSON.stringify( value );
			return s && s.length <= max ? JSON.parse( s ) : undefined;
		} catch ( e ) {
			return undefined;
		}
	}

	function attr( a ) {
		a = a || {};
		var out = {
			type: a.type,
			enum: Array.isArray( a.enum ) ? a.enum.slice( 0, 100 ) : undefined,
			source: a.source,
			selector: a.selector,
			attribute: a.attribute,
			role: a.role !== undefined ? a.role : a.__experimentalRole,
			items: a.items && a.items.type ? { type: a.items.type } : undefined,
		};
		if ( Object.prototype.hasOwnProperty.call( a, 'default' ) ) {
			var d = json( a.default, MAX_DEFAULT );
			if ( d !== undefined ) {
				out.default = d;
			}
		}
		if ( a.query && typeof a.query === 'object' ) {
			out.query = {};
			Object.keys( a.query ).forEach( function ( k ) {
				out.query[ k ] = attr( a.query[ k ] );
			} );
		}
		return out;
	}

	function attrs( all ) {
		var out = {};
		Object.keys( all || {} ).forEach( function ( k ) {
			out[ k ] = attr( all[ k ] );
		} );
		return out;
	}

	function serialize( block ) {
		try {
			var html = wp.blocks.serialize( block );
			return html && html.length <= MAX_SAMPLE ? html : undefined;
		} catch ( e ) {
			return undefined;
		}
	}

	function create( name, attributes, inner ) {
		return wp.blocks.createBlock( name, attributes || {}, inner || [] );
	}

	function sample( t ) {
		try {
			var ex = t.example || {};
			var inner = ( ex.innerBlocks || [] ).map( function ( b ) {
				return create( b.name, b.attributes );
			} );
			return serialize( create( t.name, ex.attributes, inner ) );
		} catch ( e ) {
			return undefined;
		}
	}

	function childSamples( t, types ) {
		var ex = t.example || {};
		if ( ex.innerBlocks && ex.innerBlocks.length ) {
			return undefined;
		}
		var out = {};
		var n = 0;
		types.forEach( function ( c ) {
			if ( n >= MAX_CHILD_SAMPLES || ! Array.isArray( c.parent ) || c.parent.indexOf( t.name ) === -1 ) {
				return;
			}
			try {
				var html = serialize( create( t.name, ex.attributes, [ create( c.name, {} ) ] ) );
				if ( html ) {
					out[ c.name ] = html;
					n++;
				}
			} catch ( e ) {}
		} );
		return n ? out : undefined;
	}

	function notInsertableAtRoot( types ) {
		try {
			var editor = wp.data.select( 'core/block-editor' );
			if ( ! editor || typeof editor.canInsertBlockType !== 'function' ) {
				return undefined;
			}
			return types
				.filter( function ( t ) {
					return ! editor.canInsertBlockType( t.name );
				} )
				.map( function ( t ) {
					return t.name;
				} );
		} catch ( e ) {
			return undefined;
		}
	}

	function capture() {
		var types = wp.blocks.getBlockTypes();
		var blocks = types.map( function ( t ) {
			var supports = t.supports || {};
			return {
				name: t.name,
				title: String( t.title || '' ).slice( 0, 120 ),
				category: t.category,
				api_version: t.apiVersion,
				parent: t.parent || null,
				ancestor: t.ancestor || null,
				allowed_blocks: t.allowedBlocks || null,
				attributes: attrs( t.attributes ),
				supports: json( supports, 4096 ) || {},
				provides_context: json( t.providesContext, 1024 ),
				uses_context: t.usesContext,
				styles: ( t.styles || [] ).map( function ( s ) {
					return s.name;
				} ).slice( 0, 20 ),
				variations: ( t.variations || [] ).slice( 0, 20 ).map( function ( v ) {
					return {
						name: v.name,
						title: String( v.title || '' ).slice( 0, 80 ),
						is_default: !! v.isDefault,
						attributes: json( v.attributes, 1024 ),
					};
				} ),
				inserter: supports.inserter !== false,
				deprecations: ( t.deprecated || [] ).length,
				sample_markup: sample( t ),
				sample_with_children: childSamples( t, types ),
			};
		} );
		var context = Object.assign( {}, config.context || {} );
		var hidden = notInsertableAtRoot( types );
		if ( hidden ) {
			context.not_insertable_at_root = hidden;
		}
		return wp.apiFetch( {
			path: config.path,
			method: 'POST',
			data: { blocks: blocks, context: context },
		} );
	}

	function later( fn ) {
		// Plugins that register on domReady are included: wait 2 s, then for an idle moment.
		setTimeout( function () {
			if ( typeof window.requestIdleCallback === 'function' ) {
				window.requestIdleCallback( fn, { timeout: 5000 } );
			} else {
				fn();
			}
		}, 2000 );
	}

	wp.domReady( function () {
		later( function () {
			try {
				capture().catch( function () {} );
			} catch ( e ) {}
		} );
	} );
} )();
