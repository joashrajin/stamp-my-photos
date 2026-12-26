/**
 * Stamp My Photos: logo picker and live preview on the settings screen. The
 * preview is drawn on the server with the values in the form; nothing is saved.
 * At the end: the button that moves clean files to the private folder.
 */
( function () {
	'use strict';

	var box = document.querySelector( '.stamp-my-photos-preview' );
	if ( ! box ) {
		return;
	}
	var img = box.querySelector( '.stamp-my-photos-preview-img' );
	var source = box.querySelector( '.stamp-my-photos-preview-source' );
	var corner = box.querySelector( '.stamp-my-photos-preview-corner' );
	var note = box.querySelector( '.stamp-my-photos-preview-note' );
	var form = box.closest( 'form' );
	var timer = null;

	function url() {
		var params = new URLSearchParams();
		params.set( 'action', 'stamp_my_photos_preview' );
		params.set( '_wpnonce', box.getAttribute( 'data-nonce' ) );
		params.set( 'source', source.value );
		if ( corner.checked ) {
			params.set( 'corner', '1' );
		}
		Array.prototype.forEach.call( form.querySelectorAll( '[name^="stamp_my_photos_settings["]' ), function ( field ) {
			if ( ( field.type === 'checkbox' || field.type === 'radio' ) && ! field.checked ) {
				return;
			}
			params.set( field.name, field.value );
		} );
		return box.getAttribute( 'data-endpoint' ) + '?' + params.toString();
	}

	function refresh() {
		window.clearTimeout( timer );
		timer = window.setTimeout( function () {
			box.classList.add( 'is-loading' );
			img.src = url();
		}, 250 );
	}

	function showNote( text ) {
		note.textContent = text;
		note.hidden = ! text;
		img.hidden = !! text;
	}

	img.addEventListener( 'load', function () {
		box.classList.remove( 'is-loading' );
		showNote( '' );
		img.removeAttribute( 'width' );
		img.removeAttribute( 'height' );
	} );
	// No picture came back: ask again for the reason, which is sent as JSON.
	img.addEventListener( 'error', function () {
		var failed = img.src;
		var show = function ( text ) {
			if ( img.src === failed ) {
				box.classList.remove( 'is-loading' );
				showNote( text || note.getAttribute( 'data-failed' ) );
			}
		};
		window.fetch( failed, { credentials: 'same-origin' } ).then( function ( response ) {
			return response.json();
		} ).then( function ( answer ) {
			show( typeof answer.data === 'string' ? answer.data : '' );
		} ).catch( function () {
			show( '' );
		} );
	} );
	form.addEventListener( 'input', function ( event ) {
		if ( event.target.name && event.target.name.indexOf( 'stamp_my_photos_settings[' ) === 0 ) {
			refresh();
		}
	} );
	form.addEventListener( 'change', function ( event ) {
		if ( event.target.name && event.target.name.indexOf( 'stamp_my_photos_settings[' ) === 0 ) {
			refresh();
		}
	} );
	source.addEventListener( 'change', refresh );
	corner.addEventListener( 'change', refresh );
	var logo = form.querySelector( '.stamp-my-photos-logo' );
	if ( logo && window.wp && window.wp.media ) {
		var field = logo.querySelector( 'input[type="hidden"]' );
		var picture = logo.querySelector( '.stamp-my-photos-logo-img' );
		var remove = logo.querySelector( '.stamp-my-photos-logo-remove' );
		var frame = null;

		var setLogo = function ( id, src ) {
			field.value = id;
			picture.hidden = ! src;
			picture.src = src;
			remove.hidden = ! id;
			refresh();
		};
		logo.querySelector( '.stamp-my-photos-logo-choose' ).addEventListener( 'click', function () {
			if ( ! frame ) {
				frame = window.wp.media( {
					title: logo.getAttribute( 'data-title' ),
					button: { text: logo.getAttribute( 'data-button' ) },
					library: { type: 'image/png' },
					multiple: false
				} );
				frame.on( 'select', function () {
					var item = frame.state().get( 'selection' ).first().toJSON();
					setLogo( item.id, item.sizes && item.sizes.medium ? item.sizes.medium.url : item.url );
				} );
			}
			frame.open();
		} );
		remove.addEventListener( 'click', function () {
			setLogo( 0, '' );
		} );
	}

	refresh();
}() );

( function () {
	'use strict';

	var box = document.querySelector( '.stamp-my-photos-move[data-nonce]' );
	if ( ! box ) {
		return;
	}
	var button = box.querySelector( 'button' );
	var line = box.querySelector( '.stamp-my-photos-move-status' );
	var list = box.querySelector( '.stamp-my-photos-move-list' );
	var items = list.querySelector( 'ul' );
	var max = Number( box.getAttribute( 'data-max' ) );
	var moved = 0;
	var stay = 0;

	function say( name, one, two ) {
		return box.getAttribute( 'data-' + name ).replace( '%1$d', one ).replace( '%2$d', two );
	}

	// A photo with files that something still uses: its name as a link, and which files.
	function note( photo ) {
		if ( items.children.length >= max ) {
			return;
		}
		var item = document.createElement( 'li' );
		var link = document.createElement( 'a' );
		link.href = photo.url;
		link.textContent = photo.name;
		item.appendChild( link );
		item.appendChild( document.createTextNode( ': ' + photo.text ) );
		items.appendChild( item );
		list.hidden = false;
	}

	// The server does some photos in each request, so a long run never meets a time limit.
	function next( after ) {
		var request = new FormData();
		request.append( 'action', 'stamp_my_photos_move' );
		request.append( 'nonce', box.getAttribute( 'data-nonce' ) );
		request.append( 'after', after );
		window.fetch( box.getAttribute( 'data-endpoint' ), { method: 'POST', credentials: 'same-origin', body: request } ).then( function ( response ) {
			return response.json();
		} ).then( function ( answer ) {
			if ( ! answer.success ) {
				throw new Error();
			}
			moved += answer.data.moved;
			stay += answer.data.stay;
			answer.data.list.forEach( note );
			if ( answer.data.left ) {
				line.textContent = say( 'working', moved + stay, moved + stay + answer.data.left );
				next( answer.data.after );
				return;
			}
			line.textContent = say( 'done', moved ) + ( stay ? ' ' + say( 'stay', stay ) : '' );
			if ( stay > max ) {
				var more = document.createElement( 'li' );
				more.textContent = say( 'more', stay - max );
				items.appendChild( more );
			}
			// With files that stay, the button is for after the owner has changed what uses them.
			button.hidden = ! stay;
			button.disabled = false;
			box.querySelector( '.stamp-my-photos-move-intro' ).hidden = true;
		} ).catch( function () {
			line.textContent = say( 'failed' );
			button.disabled = false;
		} );
	}

	button.addEventListener( 'click', function () {
		button.disabled = true;
		moved = 0;
		stay = 0;
		line.textContent = '…';
		items.textContent = '';
		list.hidden = true;
		next( 0 );
	} );
}() );
