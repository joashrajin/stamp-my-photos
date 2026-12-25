/**
 * Stamp My Photos: Media Library bulk actions (one image per request, with a
 * progress line) and the Add, Update and Remove buttons in the attachment
 * details.
 */
( function () {
	'use strict';

	var data = window.stampMyPhotosData;
	if ( ! data ) {
		return;
	}

	/*
	 * Add, Update and Remove move the image to a new file and rewrite the saved
	 * posts that use it. A post open in an editor (block editor, classic editor, site
	 * editor, widgets, Customizer) keeps the old address in its unsaved
	 * content and would put it back on the next save, so the buttons only work
	 * in the Media Library and on the attachment's own edit screen.
	 */
	var classes = document.body.classList;
	var context = classes.contains( 'upload-php' ) || ( classes.contains( 'post-php' ) && classes.contains( 'post-type-attachment' ) ) ? 'library' : 'editor';

	function format( text ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return text.replace( /%(\d+)\$[sd]/g, function ( match, n ) {
			var value = args[ parseInt( n, 10 ) - 1 ];
			return value === undefined ? match : String( value );
		} );
	}

	function send( id, op, bulk, sure ) {
		var request = new FormData();
		request.append( 'action', 'stamp_my_photos_process' );
		request.append( 'nonce', data.nonce );
		request.append( 'id', id );
		request.append( 'op', op );
		request.append( 'context', context );
		if ( bulk ) {
			request.append( 'bulk', '1' );
		}
		if ( sure ) {
			request.append( 'sure', '1' );
		}
		return fetch( data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: request } )
			.then( function ( response ) {
				return response.json().catch( function () {
					return { success: false, data: { message: data.i18n.failed } };
				} );
			} )
			.catch( function () {
				return { success: false, data: { message: data.i18n.failed } };
			} );
	}

	/**
	 * Add, Update and Remove move the image to a new file, and the old address
	 * can be dead. WordPress printed it in the row of the list and on the
	 * edit screen: put the new address, file name and picture there.
	 */
	function showFile( root, file ) {
		var field = root.querySelector( '#attachment_url' );
		var button = root.querySelector( '[data-clipboard-text]' );
		var old = field ? field.value : button && button.getAttribute( 'data-clipboard-text' );
		if ( ! old || ! file.url ) {
			return;
		}
		if ( field ) {
			field.value = file.url;
		}
		[ 'href', 'data-clipboard-text' ].forEach( function ( name ) {
			Array.prototype.forEach.call( root.querySelectorAll( '[' + name + ']' ), function ( node ) {
				if ( node.getAttribute( name ) === old ) {
					node.setAttribute( name, file.url );
				}
			} );
		} );
		var label = root.querySelector( '.misc-pub-filename strong, .filename' );
		if ( label && file.name ) {
			label.lastChild.textContent = file.name;
		}
		var picture = root.querySelector( '.wp_attachment_image .thumbnail' );
		if ( picture && file.image ) {
			picture.src = file.image;
		}
	}

	/* ---------- List view bulk actions ---------- */

	var actions = {
		stamp_my_photos_add: { op: 'add', question: data.i18n.confirmAdd },
		stamp_my_photos_update: { op: 'update', question: data.i18n.confirmUpd },
		stamp_my_photos_remove: { op: 'remove', question: data.i18n.confirmDel }
	};
	var form = document.getElementById( 'posts-filter' );
	if ( form && document.body.classList.contains( 'upload-php' ) ) {
		// Older browsers do not say which button sent the form: remember it.
		var pressed = null;
		form.addEventListener( 'click', function ( event ) {
			pressed = event.target.closest ? event.target.closest( '[type="submit"]' ) : null;
		} );
		form.addEventListener( 'submit', function ( event ) {
			// The Filter and Search buttons are in the same form: only the two
			// Apply buttons start a run. For the others the action is unset, or
			// the server would run it along with a search.
			var button = event.submitter || pressed;
			var selects = { doaction: 'action', doaction2: 'action2' };
			if ( ! button || ! selects[ button.id ] ) {
				Array.prototype.forEach.call( form.querySelectorAll( '[name="action"], [name="action2"]' ), function ( other ) {
					if ( actions[ other.value ] ) {
						other.value = '-1';
					}
				} );
				return;
			}
			var select = form.querySelector( '[name="' + selects[ button.id ] + '"]' );
			var action = select ? actions[ select.value ] : null;
			if ( ! action ) {
				return;
			}
			event.preventDefault();

			var boxes = Array.prototype.slice.call( form.querySelectorAll( 'input[name="media[]"]:checked' ) );
			if ( ! boxes.length ) {
				window.alert( data.i18n.none );
				return;
			}
			if ( ! window.confirm( action.question ) ) {
				return;
			}
			runBulk( boxes, action.op );
		} );
	}

	function fileName( row ) {
		var cell = row ? row.querySelector( '.filename' ) : null;
		if ( ! cell ) {
			return '';
		}
		var copy = cell.cloneNode( true );
		Array.prototype.forEach.call( copy.querySelectorAll( '.screen-reader-text' ), function ( node ) {
			node.remove();
		} );
		return copy.textContent.trim();
	}

	// Nothing went wrong: there was nothing to do, or no clean copy to do it with.
	var skips = [ 'stamp_my_photos_skipped', 'stamp_my_photos_already', 'stamp_my_photos_replaced', 'stamp_my_photos_changed', 'stamp_my_photos_not_marked', 'stamp_my_photos_upload', 'stamp_my_photos_no_backup' ];

	function runBulk( boxes, op, sure ) {
		var anchor = document.querySelector( '.wp-header-end' ) || form;
		var notice = document.createElement( 'div' );
		notice.className = 'notice notice-info stamp-my-photos-progress';
		var line = document.createElement( 'p' );
		line.setAttribute( 'role', 'status' );
		line.setAttribute( 'aria-live', 'polite' );
		var stop = document.createElement( 'button' );
		stop.type = 'button';
		stop.className = 'button-link';
		stop.textContent = data.i18n.stop;
		var log = document.createElement( 'ul' );
		log.className = 'stamp-my-photos-log-list';
		notice.appendChild( line );
		notice.appendChild( log );
		line.after( stop );
		anchor.parentNode.insertBefore( notice, anchor.nextSibling );
		// The button that started it can be far below, at the end of the list.
		notice.scrollIntoView( { block: 'center' } );

		var stopped = false;
		stop.addEventListener( 'click', function () {
			stopped = true;
		} );

		var total = boxes.length;
		var done = 0, skipped = 0, failed = 0, posts = 0;
		var index = 0;
		var unsure = []; // Images to ask about at the end, all at once.
		var names = document.createElement( 'ul' );
		names.className = 'stamp-my-photos-log-list';

		function next() {
			if ( stopped || index >= total ) {
				finish();
				return;
			}
			var box = boxes[ index ];
			var id = box.value;
			var row = document.getElementById( 'post-' + id );
			var title = fileName( row ) || '#' + id;
			index++;
			line.textContent = format( data.i18n.working, index, total, title );

			send( id, op, true, sure ).then( function ( result ) {
				var payload = result && result.data ? result.data : {};
				if ( result && result.success ) {
					done++;
					posts += payload.posts || 0;
					if ( row ) {
						showFile( row, payload );
					}
					if ( payload.note ) {
						addLog( title + ': ' + payload.note );
					}
				} else if ( payload.ask && payload.many ) {
					skipped++;
					unsure.push( box );
					addLog( title, names );
				} else if ( skips.indexOf( payload.code ) !== -1 ) {
					skipped++;
					addLog( title + ': ' + payload.message );
				} else {
					failed++;
					addLog( title + ': ' + ( payload.message || data.i18n.failed ) );
				}
				if ( row && payload.column ) {
					var cell = row.querySelector( '.column-stamp_my_photos' );
					if ( cell ) {
						cell.innerHTML = payload.column;
					}
				}
				box.checked = false;
				next();
			} );
		}

		function addLog( text, list ) {
			var item = document.createElement( 'li' );
			item.textContent = text;
			( list || log ).appendChild( item );
		}

		function finish() {
			stop.remove();
			notice.className = 'notice ' + ( failed ? 'notice-warning' : 'notice-success' ) + ' stamp-my-photos-progress';
			line.textContent = ( stopped ? data.i18n.stopped + ' ' : '' ) + format( data.i18n.finished, done, skipped, failed, posts ) + ' ';
			var link = document.createElement( 'a' );
			link.href = window.location.href;
			link.textContent = data.i18n.reload;
			line.appendChild( link );
			if ( unsure.length ) {
				var question = document.createElement( 'p' );
				question.textContent = format( data.i18n.changed, unsure.length );
				var go = document.createElement( 'button' );
				go.type = 'button';
				go.className = 'button';
				go.textContent = data.i18n.goOn;
				go.addEventListener( 'click', function () {
					question.remove();
					names.remove();
					go.remove();
					runBulk( unsure, op, true );
				} );
				log.after( question, names, go );
			}
		}

		next();
	}

	/* ---------- Attachment details: Add, Update, Remove ---------- */

	/**
	 * Reloads the attachment so the media modal shows the new file, then
	 * redraws the grid view's details panel (it does not redraw on its own).
	 */
	function refreshModel( id, message ) {
		var media = window.wp && window.wp.media;
		if ( ! media || ! media.attachment ) {
			return;
		}
		var model = media.attachment( id );
		if ( ! model || ! model.fetch ) {
			return;
		}
		model.fetch().done( function () {
			var frame = media.frames && media.frames.edit;
			if ( frame && frame.model === model && typeof frame.rerender === 'function' ) {
				// The panel saves its fields when it is redrawn, the old
				// address too, and would show that again.
				frame.$( '[data-setting="url"] input' ).val( model.get( 'url' ) );
				frame.rerender( model );
				var note = document.querySelector( '.media-modal .stamp-my-photos-field[data-id="' + id + '"] .stamp-my-photos-message' );
				if ( note ) {
					note.textContent = message;
				}
			}
		} );
	}

	/**
	 * Outside the Media Library the field only shows the status: the buttons
	 * are taken out and a note says where to change the watermark.
	 */
	function lockFields( root ) {
		var fields = root.querySelectorAll ? root.querySelectorAll( '.stamp-my-photos-field' ) : [];
		if ( root.classList && root.classList.contains( 'stamp-my-photos-field' ) ) {
			fields = [ root ];
		}
		Array.prototype.forEach.call( fields, function ( field ) {
			var buttons = field.querySelectorAll( '.stamp-my-photos-button' );
			if ( ! buttons.length ) {
				return;
			}
			Array.prototype.forEach.call( buttons, function ( b ) {
				b.remove();
			} );
			var note = field.querySelector( '.stamp-my-photos-message' );
			if ( note ) {
				note.textContent = data.i18n.useLibrary;
			}
		} );
	}

	if ( 'editor' === context ) {
		lockFields( document );
		if ( window.MutationObserver ) {
			new window.MutationObserver( function ( records ) {
				records.forEach( function ( record ) {
					Array.prototype.forEach.call( record.addedNodes, function ( node ) {
						if ( 1 === node.nodeType ) {
							lockFields( node );
						}
					} );
				} );
			} ).observe( document.body, { childList: true, subtree: true } );
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '.stamp-my-photos-button' ) : null;
		if ( ! button ) {
			return;
		}
		event.preventDefault();
		var field = button.closest( '.stamp-my-photos-field' );
		if ( 'editor' === context ) {
			lockFields( field || button );
			return;
		}
		var message = field ? field.querySelector( '.stamp-my-photos-message' ) : null;
		var id = button.getAttribute( 'data-id' );
		var op = button.getAttribute( 'data-op' );
		var buttons = field ? field.querySelectorAll( 'button' ) : [ button ];
		Array.prototype.forEach.call( buttons, function ( b ) {
			b.disabled = true;
		} );
		if ( message ) {
			message.textContent = data.i18n.busy;
		}

		run( false );

		function run( sure ) {
			send( id, op, false, sure ).then( function ( result ) {
				answer( result, sure );
			} );
		}

		function answer( result, sure ) {
			var payload = result && result.data ? result.data : {};
			if ( payload.ask && ! sure && window.confirm( payload.ask ) ) {
				run( true );
				return;
			}
			if ( result && result.success && field ) {
				var wrap = document.createElement( 'div' );
				wrap.innerHTML = payload.field;
				var fresh = wrap.firstElementChild;
				field.replaceWith( fresh );
				var note = fresh.querySelector( '.stamp-my-photos-message' );
				if ( note ) {
					note.textContent = payload.message;
				}
				if ( ! classes.contains( 'upload-php' ) ) {
					showFile( document, payload );
				}
				refreshModel( id, payload.message );
				return;
			}
			Array.prototype.forEach.call( buttons, function ( b ) {
				b.disabled = false;
			} );
			if ( message ) {
				message.textContent = payload.message || data.i18n.failed;
			}
		}
	} );
}() );
