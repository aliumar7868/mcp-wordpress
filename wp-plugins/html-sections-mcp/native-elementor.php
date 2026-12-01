<?php
/**
 * Native Elementor editing for MCP.
 *
 * Edits classic (V3) and newer Elementor elements in place, exactly as the Elementor editor stores them:
 * read elements, update widget settings, duplicate / move / delete elements, replace exact text inside a
 * setting, plus SEO meta (Rank Math), image alt text and per page JSON-LD schema.
 * Every Elementor change is saved through Elementor's own Document::save(), so the edit mode, CSS cache
 * and revision history behave the same as a save from the editor.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const HSM_NE_TEXT_KEYS = array( 'title', 'editor', 'text', 'title_text', 'description_text', 'ending_number', 'suffix', 'prefix', 'link_text', 'button_text', 'tab_title', 'tab_content', 'testimonial_content', 'html', 'caption', '_title' );

add_action(
	'wp_abilities_api_categories_init',
	static function () {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				'native-elementor',
				array(
					'label'       => 'Native Elementor editing',
					'description' => 'Edit existing Elementor widgets, sections and containers in place, plus SEO meta, image alt text and schema.',
				)
			);
		}
	}
);

/* ------------------------------------------------------------------------- *
 * Helpers
 * ------------------------------------------------------------------------- */

function hsm_ne_check_post( $post_id ) {
	if ( ! class_exists( '\Elementor\Plugin' ) ) {
		return new WP_Error( 'ne_no_elementor', 'Elementor is not active.' );
	}
	$post = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'ne_not_found', 'Post not found.' );
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'ne_forbidden', 'You cannot edit this post.' );
	}
	return $post;
}

/** Path of indices to the element with this id, or null. */
function hsm_ne_find( array $elements, $id, array $prefix = array() ) {
	foreach ( $elements as $i => $el ) {
		if ( is_array( $el ) && isset( $el['id'] ) && (string) $el['id'] === (string) $id ) {
			return array_merge( $prefix, array( $i ) );
		}
		if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
			$p = hsm_ne_find( $el['elements'], $id, array_merge( $prefix, array( $i ) ) );
			if ( null !== $p ) {
				return $p;
			}
		}
	}
	return null;
}

/** Reference to the list that holds the element at $path (its last index is the position in that list). */
function &hsm_ne_list_ref( array &$tree, array $path ) {
	$list = &$tree;
	$last = count( $path ) - 1;
	for ( $n = 0; $n < $last; $n++ ) {
		$list = &$list[ $path[ $n ] ]['elements'];
	}
	return $list;
}

/** Deep copy with fresh ids for the element and all its children. */
function hsm_ne_clone( array $el ) {
	$el['id'] = html_sections_mcp_new_id();
	if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
		foreach ( $el['elements'] as $i => $child ) {
			$el['elements'][ $i ] = hsm_ne_clone( $child );
		}
	}
	return $el;
}

function hsm_ne_preview( array $settings ) {
	$parts = array();
	foreach ( HSM_NE_TEXT_KEYS as $k ) {
		if ( isset( $settings[ $k ] ) && is_scalar( $settings[ $k ] ) && '' !== trim( (string) $settings[ $k ] ) ) {
			$parts[] = $k . ': ' . trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $settings[ $k ] ) ) );
		}
	}
	foreach ( array( 'tabs', 'icon_list', 'slides', 'social_icon_list', 'price_list' ) as $rk ) {
		if ( ! empty( $settings[ $rk ] ) && is_array( $settings[ $rk ] ) ) {
			$parts[] = $rk . ': ' . count( $settings[ $rk ] ) . ' items';
		}
	}
	if ( ! empty( $settings['link']['url'] ) ) {
		$parts[] = 'link: ' . $settings['link']['url'];
	}
	$s = implode( ' | ', $parts );
	return strlen( $s ) > 220 ? substr( $s, 0, 217 ) . '...' : $s;
}

function hsm_ne_outline( array $elements, $depth, array &$out, $search ) {
	foreach ( $elements as $el ) {
		if ( ! is_array( $el ) || ! isset( $el['id'] ) ) {
			continue;
		}
		$settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
		$row      = array(
			'id'     => $el['id'],
			'depth'  => $depth,
			'type'   => isset( $el['widgetType'] ) ? $el['widgetType'] : ( isset( $el['elType'] ) ? $el['elType'] : '' ),
			'inner'  => ! empty( $el['isInner'] ),
			'text'   => hsm_ne_preview( $settings ),
		);
		if ( ! empty( $settings['_title'] ) ) {
			$row['layer'] = $settings['_title'];
		}
		if ( ! empty( $settings['hide_desktop'] ) || ! empty( $settings['hide_tablet'] ) || ! empty( $settings['hide_mobile'] ) ) {
			$row['hidden_on'] = array_values( array_filter( array( ! empty( $settings['hide_desktop'] ) ? 'desktop' : '', ! empty( $settings['hide_tablet'] ) ? 'tablet' : '', ! empty( $settings['hide_mobile'] ) ? 'mobile' : '' ) ) );
		}
		if ( '' === $search || false !== stripos( wp_json_encode( $settings ), $search ) ) {
			$out[] = $row;
		}
		if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
			hsm_ne_outline( $el['elements'], $depth + 1, $out, $search );
		}
	}
}

function hsm_ne_register( $name, $label, $description, array $properties, array $required, $callback, $readonly, $permission = null ) {
	wp_register_ability(
		$name,
		array(
			'label'               => $label,
			'description'         => $description,
			'category'            => 'native-elementor',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => $properties,
				'required'             => $required,
				'additionalProperties' => false,
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => $permission ? $permission : static function () {
				return current_user_can( 'edit_posts' );
			},
			'execute_callback'    => $callback,
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true, 'type' => 'tool' ),
				'annotations'  => array( 'readonly' => $readonly, 'destructive' => false, 'idempotent' => $readonly ),
			),
		)
	);
}

/* ------------------------------------------------------------------------- *
 * Abilities
 * ------------------------------------------------------------------------- */

add_action(
	'wp_abilities_api_init',
	static function () {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		hsm_ne_register(
			'native-elementor/read',
			'Read Elementor elements',
			'Read only. Works on any Elementor document (page, post, Theme Builder header/footer). Without element_id: returns an outline of every element in order (id, depth, type, layer name, short text preview, responsive visibility). With `search`: only elements whose settings contain that text (case insensitive). With element_id: returns that element\'s full settings and children exactly as stored, ready to be edited and sent back.',
			array(
				'post_id'    => array( 'type' => 'integer', 'minimum' => 1 ),
				'element_id' => array( 'type' => 'string' ),
				'search'     => array( 'type' => 'string' ),
			),
			array( 'post_id' ),
			'hsm_ne_read',
			true
		);

		hsm_ne_register(
			'native-elementor/edit',
			'Edit Elementor elements in place',
			'Applies 1 to 50 operations to one Elementor document, in order, then saves once through Elementor (creates a revision, clears the CSS cache). Works on classic V3 widgets, sections, columns and containers. Actions: "update" merges `settings` into the element (a key set to null is removed; repeater lists such as accordion `tabs` or `icon_list` must be sent complete); "replace_text" replaces `old` with `new` in the string setting `key` (must occur exactly once); "duplicate" deep copies the element with fresh ids right after itself (returns new_element_id; later operations in the same call may use it); "move" moves the element under `new_parent_id` at `index` (default: end); "delete" removes it. If any operation fails, nothing is saved.',
			array(
				'post_id'    => array( 'type' => 'integer', 'minimum' => 1 ),
				'operations' => array(
					'type'     => 'array',
					'minItems' => 1,
					'maxItems' => 50,
					'items'    => array(
						'type'                 => 'object',
						'properties'           => array(
							'action'        => array( 'type' => 'string', 'enum' => array( 'update', 'replace_text', 'duplicate', 'move', 'delete' ) ),
							'element_id'    => array( 'type' => 'string', 'minLength' => 1, 'description' => 'Element id, or "$N" for the new_element_id produced by operation N (0 based) of this call.' ),
							'settings'      => array( 'type' => 'object' ),
							'key'           => array( 'type' => 'string' ),
							'old'           => array( 'type' => 'string' ),
							'new'           => array( 'type' => 'string' ),
							'new_parent_id' => array( 'type' => 'string' ),
							'index'         => array( 'type' => 'integer', 'minimum' => 0 ),
						),
						'required'             => array( 'action', 'element_id' ),
						'additionalProperties' => false,
					),
				),
			),
			array( 'post_id', 'operations' ),
			'hsm_ne_edit',
			false,
			static function () {
				return current_user_can( 'edit_posts' ) && current_user_can( 'unfiltered_html' );
			}
		);

		hsm_ne_register(
			'native-elementor/seo-meta',
			'Read or set Rank Math SEO fields',
			'Reads or sets the Rank Math SEO title, meta description and focus keyword of a post or page. Omit all three fields to read. An empty string clears a field. Reports whether Rank Math is active (values are stored either way and used once it is).',
			array(
				'post_id'       => array( 'type' => 'integer', 'minimum' => 1 ),
				'title'         => array( 'type' => 'string' ),
				'description'   => array( 'type' => 'string' ),
				'focus_keyword' => array( 'type' => 'string' ),
			),
			array( 'post_id' ),
			'hsm_ne_seo_meta',
			false
		);

		hsm_ne_register(
			'native-elementor/image-alt',
			'Read or set image alt text',
			'Reads or sets the alt text of a Media Library image (attachment id). Omit `alt` to read. Elementor image widgets use this alt text unless the widget overrides it.',
			array(
				'attachment_id' => array( 'type' => 'integer', 'minimum' => 1 ),
				'alt'           => array( 'type' => 'string' ),
			),
			array( 'attachment_id' ),
			'hsm_ne_image_alt',
			false,
			static function () {
				return current_user_can( 'upload_files' );
			}
		);

		hsm_ne_register(
			'native-elementor/page-schema',
			'Read or set JSON-LD schema for one page',
			'Stores JSON-LD for one post or page and prints it in <head> as <script type="application/ld+json">. `schema` must be valid JSON (an object, or an array of objects). Omit to read; an empty string removes it.',
			array(
				'post_id' => array( 'type' => 'integer', 'minimum' => 1 ),
				'schema'  => array( 'type' => 'string' ),
			),
			array( 'post_id' ),
			'hsm_ne_page_schema',
			false
		);
	}
);

/* ------------------------------------------------------------------------- *
 * Callbacks
 * ------------------------------------------------------------------------- */

function hsm_ne_read( $input ) {
	$post_id = (int) $input['post_id'];
	$post    = hsm_ne_check_post( $post_id );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$tree = html_sections_mcp_read_tree( $post_id );
	$base = array(
		'post_id'   => $post_id,
		'post_type' => $post->post_type,
		'status'    => $post->post_status,
		'title'     => $post->post_title,
		'link'      => get_permalink( $post_id ),
	);
	if ( ! empty( $input['element_id'] ) ) {
		$path = hsm_ne_find( $tree, $input['element_id'] );
		if ( null === $path ) {
			return new WP_Error( 'ne_element_not_found', 'No element with that id in this document.' );
		}
		$list            = &hsm_ne_list_ref( $tree, $path );
		$base['element'] = $list[ end( $path ) ];
		return $base;
	}
	$out = array();
	hsm_ne_outline( $tree, 0, $out, isset( $input['search'] ) ? (string) $input['search'] : '' );
	$base['elements'] = $out;
	return $base;
}

function hsm_ne_edit( $input ) {
	$post_id = (int) $input['post_id'];
	$post    = hsm_ne_check_post( $post_id );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$document = \Elementor\Plugin::$instance->documents->get( $post_id, false );
	if ( ! $document ) {
		return new WP_Error( 'ne_no_document', 'Could not load the Elementor document.' );
	}

	$tree    = html_sections_mcp_read_tree( $post_id );
	$results = array();
	$new_ids = array();

	foreach ( $input['operations'] as $n => $op ) {
		$id = (string) $op['element_id'];
		if ( preg_match( '/^\$(\d+)$/', $id, $m ) ) {
			if ( ! isset( $new_ids[ (int) $m[1] ] ) ) {
				return new WP_Error( 'ne_bad_reference', "Operation $n refers to $id, which produced no new element. Nothing was saved." );
			}
			$id = $new_ids[ (int) $m[1] ];
		}
		$path = hsm_ne_find( $tree, $id );
		if ( null === $path ) {
			return new WP_Error( 'ne_element_not_found', "Operation $n: no element with id $id. Nothing was saved." );
		}
		$list = &hsm_ne_list_ref( $tree, $path );
		$i    = end( $path );
		$res  = array( 'op' => $n, 'action' => $op['action'], 'element_id' => $id );

		switch ( $op['action'] ) {
			case 'update':
				if ( empty( $op['settings'] ) || ! is_array( $op['settings'] ) ) {
					return new WP_Error( 'ne_bad_op', "Operation $n: update needs a settings object. Nothing was saved." );
				}
				if ( ! isset( $list[ $i ]['settings'] ) || ! is_array( $list[ $i ]['settings'] ) ) {
					$list[ $i ]['settings'] = array();
				}
				foreach ( $op['settings'] as $k => $v ) {
					if ( null === $v ) {
						unset( $list[ $i ]['settings'][ $k ] );
					} else {
						$list[ $i ]['settings'][ $k ] = $v;
					}
				}
				$res['keys'] = array_keys( $op['settings'] );
				break;

			case 'replace_text':
				if ( ! isset( $op['key'], $op['old'], $op['new'] ) || '' === $op['old'] ) {
					return new WP_Error( 'ne_bad_op', "Operation $n: replace_text needs key, old and new. Nothing was saved." );
				}
				$cur = isset( $list[ $i ]['settings'][ $op['key'] ] ) ? $list[ $i ]['settings'][ $op['key'] ] : null;
				if ( ! is_string( $cur ) ) {
					return new WP_Error( 'ne_bad_op', "Operation $n: setting {$op['key']} is not text on $id. Nothing was saved." );
				}
				$count = substr_count( $cur, $op['old'] );
				if ( 1 !== $count ) {
					return new WP_Error( 'ne_ambiguous', "Operation $n: the old text occurs $count times in {$op['key']} of $id; it must occur exactly once. Nothing was saved." );
				}
				$list[ $i ]['settings'][ $op['key'] ] = str_replace( $op['old'], $op['new'], $cur );
				break;

			case 'duplicate':
				$copy = hsm_ne_clone( $list[ $i ] );
				array_splice( $list, $i + 1, 0, array( $copy ) );
				$new_ids[ $n ]          = $copy['id'];
				$res['new_element_id'] = $copy['id'];
				break;

			case 'delete':
				array_splice( $list, $i, 1 );
				break;

			case 'move':
				if ( empty( $op['new_parent_id'] ) ) {
					return new WP_Error( 'ne_bad_op', "Operation $n: move needs new_parent_id. Nothing was saved." );
				}
				$moving = $list[ $i ];
				array_splice( $list, $i, 1 );
				unset( $list );
				$parent_id = (string) $op['new_parent_id'];
				if ( preg_match( '/^\$(\d+)$/', $parent_id, $pm ) && isset( $new_ids[ (int) $pm[1] ] ) ) {
					$parent_id = $new_ids[ (int) $pm[1] ];
				}
				$ppath = hsm_ne_find( $tree, $parent_id );
				if ( null === $ppath ) {
					return new WP_Error( 'ne_element_not_found', "Operation $n: new parent $parent_id not found (or it is inside the moved element). Nothing was saved." );
				}
				$plist = &hsm_ne_list_ref( $tree, $ppath );
				$pi    = end( $ppath );
				if ( ! isset( $plist[ $pi ]['elements'] ) || ! is_array( $plist[ $pi ]['elements'] ) ) {
					$plist[ $pi ]['elements'] = array();
				}
				$at = isset( $op['index'] ) ? min( (int) $op['index'], count( $plist[ $pi ]['elements'] ) ) : count( $plist[ $pi ]['elements'] );
				array_splice( $plist[ $pi ]['elements'], $at, 0, array( $moving ) );
				unset( $plist );
				break;
		}
		unset( $list );
		$results[] = $res;
	}

	if ( false === $document->save( array( 'elements' => $tree ) ) ) {
		return new WP_Error( 'ne_save_failed', 'Elementor refused to save the document.' );
	}
	if ( function_exists( 'clean_post_cache' ) ) {
		clean_post_cache( $post_id );
	}

	// Confirm every touched element exists (or is gone, for deletes) in what is now stored.
	$stored  = html_sections_mcp_read_tree( $post_id );
	$deleted = array();
	foreach ( $results as $r ) {
		if ( 'delete' === $r['action'] ) {
			$deleted[ $r['element_id'] ] = true;
		}
	}
	foreach ( $results as &$r ) {
		if ( 'duplicate' === $r['action'] ) {
			$r['verified'] = isset( $deleted[ $r['new_element_id'] ] ) || null !== hsm_ne_find( $stored, $r['new_element_id'] );
			continue;
		}
		$exists        = null !== hsm_ne_find( $stored, $r['element_id'] );
		$r['verified'] = ( 'delete' === $r['action'] ) ? ! $exists : ( $exists || isset( $deleted[ $r['element_id'] ] ) );
	}
	unset( $r );

	return array(
		'post_id'    => $post_id,
		'status'     => get_post_status( $post_id ),
		'link'       => get_permalink( $post_id ),
		'operations' => $results,
	);
}

function hsm_ne_seo_meta( $input ) {
	$post_id = (int) $input['post_id'];
	if ( ! get_post( $post_id ) ) {
		return new WP_Error( 'ne_not_found', 'Post not found.' );
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'ne_forbidden', 'You cannot edit this post.' );
	}
	$map = array(
		'title'         => 'rank_math_title',
		'description'   => 'rank_math_description',
		'focus_keyword' => 'rank_math_focus_keyword',
	);
	foreach ( $map as $field => $meta ) {
		if ( array_key_exists( $field, $input ) ) {
			$value = sanitize_text_field( (string) $input[ $field ] );
			if ( '' === $value ) {
				delete_post_meta( $post_id, $meta );
			} else {
				update_post_meta( $post_id, $meta, $value );
			}
		}
	}
	$out = array(
		'post_id'          => $post_id,
		'rank_math_active' => defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ),
	);
	foreach ( $map as $field => $meta ) {
		$out[ $field ] = (string) get_post_meta( $post_id, $meta, true );
	}
	return $out;
}

function hsm_ne_image_alt( $input ) {
	$id = (int) $input['attachment_id'];
	if ( 'attachment' !== get_post_type( $id ) ) {
		return new WP_Error( 'ne_not_attachment', 'That id is not a Media Library item.' );
	}
	if ( ! current_user_can( 'edit_post', $id ) ) {
		return new WP_Error( 'ne_forbidden', 'You cannot edit this image.' );
	}
	if ( array_key_exists( 'alt', $input ) ) {
		update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( (string) $input['alt'] ) );
	}
	return array(
		'attachment_id' => $id,
		'url'           => wp_get_attachment_url( $id ),
		'alt'           => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
	);
}

function hsm_ne_page_schema( $input ) {
	$post_id = (int) $input['post_id'];
	if ( ! get_post( $post_id ) ) {
		return new WP_Error( 'ne_not_found', 'Post not found.' );
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'ne_forbidden', 'You cannot edit this post.' );
	}
	if ( array_key_exists( 'schema', $input ) ) {
		$raw = trim( (string) $input['schema'] );
		if ( '' === $raw ) {
			delete_post_meta( $post_id, '_hsm_ne_schema' );
		} else {
			$decoded = json_decode( $raw, true );
			if ( ! is_array( $decoded ) ) {
				return new WP_Error( 'ne_bad_json', 'schema is not valid JSON: ' . json_last_error_msg() );
			}
			update_post_meta( $post_id, '_hsm_ne_schema', wp_slash( wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
		}
	}
	$stored = (string) get_post_meta( $post_id, '_hsm_ne_schema', true );
	return array(
		'post_id' => $post_id,
		'schema'  => '' === $stored ? null : json_decode( $stored, true ),
	);
}

add_action(
	'wp_head',
	static function () {
		if ( ! is_singular() ) {
			return;
		}
		$json = (string) get_post_meta( get_queried_object_id(), '_hsm_ne_schema', true );
		if ( '' !== $json ) {
			// Re-encode so nothing stored can break out of the script tag.
			$data = json_decode( $json, true );
			if ( is_array( $data ) ) {
				echo "\n<script type=\"application/ld+json\" id=\"hsm-page-schema\">" . wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
			}
		}
	},
	5
);

/* ------------------------------------------------------------------------- *
 * Review copies: edit a draft copy, review it, then publish it onto the live document.
 * ------------------------------------------------------------------------- */

const HSM_NE_SKIP_META = array( '_edit_lock', '_edit_last', '_elementor_css', '_elementor_conditions', '_elementor_element_cache', '_elementor_page_assets', '_wp_old_slug', '_wp_trash_meta_status', '_wp_trash_meta_time', '_hsm_ne_review_of', '_hsm_ne_review_copy', '_hsm_ne_review_base' );

add_action(
	'wp_abilities_api_init',
	static function () {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		hsm_ne_register(
			'native-elementor/review-copy',
			'Create, publish or discard a review copy',
			'Lets edits be reviewed before they go live. action "create": makes a draft copy of post_id (same Elementor content, page settings and template, no Theme Builder conditions) or returns the existing one; edit the copy with native-elementor/edit and share its preview_url (needs a WordPress login). action "status": shows the copy for post_id. action "publish": post_id is the ORIGINAL; saves the copy\'s Elementor content and page settings onto the original through Elementor (creates a revision), then trashes the copy. Refuses if the original was changed after the copy was made, unless force is true. action "discard": trashes the copy without touching the original.',
			array(
				'post_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'The ORIGINAL (live) post id.' ),
				'action'  => array( 'type' => 'string', 'enum' => array( 'create', 'status', 'publish', 'discard' ) ),
				'force'   => array( 'type' => 'boolean', 'default' => false ),
			),
			array( 'post_id', 'action' ),
			'hsm_ne_review_copy',
			false,
			static function () {
				return current_user_can( 'edit_posts' ) && current_user_can( 'unfiltered_html' );
			}
		);
	}
);

function hsm_ne_review_info( $orig_id, $copy_id ) {
	$copy = $copy_id ? get_post( $copy_id ) : null;
	if ( ! $copy || 'trash' === $copy->post_status ) {
		return array( 'post_id' => $orig_id, 'copy_id' => null );
	}
	$preview = get_preview_post_link( $copy );
	if ( 'elementor_library' === $copy->post_type ) {
		$preview = add_query_arg( array( 'elementor-preview' => $copy_id ), get_permalink( $copy_id ) );
	}
	return array(
		'post_id'         => $orig_id,
		'copy_id'         => $copy_id,
		'copy_title'      => $copy->post_title,
		'preview_url'     => $preview,
		'edit_url'        => admin_url( 'post.php?post=' . $copy_id . '&action=elementor' ),
		'live_url'        => get_permalink( $orig_id ),
		'original_changed_since_copy' => hsm_ne_base_hash( $orig_id ) !== get_post_meta( $copy_id, '_hsm_ne_review_base', true ),
	);
}

function hsm_ne_review_copy( $input ) {
	$orig_id = (int) $input['post_id'];
	$orig    = hsm_ne_check_post( $orig_id );
	if ( is_wp_error( $orig ) ) {
		return $orig;
	}
	if ( get_post_meta( $orig_id, '_hsm_ne_review_of', true ) ) {
		return new WP_Error( 'ne_is_copy', 'That post is itself a review copy. Pass the original post id.' );
	}
	$copy_id = (int) get_post_meta( $orig_id, '_hsm_ne_review_copy', true );
	$live    = $copy_id && get_post( $copy_id ) && 'trash' !== get_post_status( $copy_id );

	switch ( $input['action'] ) {
		case 'status':
			return hsm_ne_review_info( $orig_id, $live ? $copy_id : 0 );

		case 'create':
			if ( $live ) {
				return hsm_ne_review_info( $orig_id, $copy_id );
			}
			$new_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => $orig->post_type,
						'post_status'  => 'draft',
						'post_title'   => '[Review] ' . $orig->post_title,
						'post_content' => $orig->post_content,
						'post_excerpt' => $orig->post_excerpt,
						'post_parent'  => $orig->post_parent,
						'menu_order'   => $orig->menu_order,
						'post_author'  => get_current_user_id(),
					)
				),
				true
			);
			if ( is_wp_error( $new_id ) ) {
				return $new_id;
			}
			foreach ( get_post_meta( $orig_id ) as $key => $values ) {
				if ( in_array( $key, HSM_NE_SKIP_META, true ) ) {
					continue;
				}
				foreach ( $values as $value ) {
					add_post_meta( $new_id, $key, wp_slash( maybe_unserialize( $value ) ) );
				}
			}
			foreach ( get_object_taxonomies( $orig->post_type ) as $tax ) {
				$terms = wp_get_object_terms( $orig_id, $tax, array( 'fields' => 'ids' ) );
				if ( ! is_wp_error( $terms ) && $terms ) {
					wp_set_object_terms( $new_id, $terms, $tax );
				}
			}
			update_post_meta( $new_id, '_hsm_ne_review_of', $orig_id );
			update_post_meta( $new_id, '_hsm_ne_review_base', hsm_ne_base_hash( $orig_id ) );
			update_post_meta( $orig_id, '_hsm_ne_review_copy', $new_id );
			return hsm_ne_review_info( $orig_id, $new_id );

		case 'discard':
			if ( $live ) {
				wp_trash_post( $copy_id );
			}
			delete_post_meta( $orig_id, '_hsm_ne_review_copy' );
			return array( 'post_id' => $orig_id, 'discarded' => (bool) $live );

		case 'publish':
			if ( ! $live ) {
				return new WP_Error( 'ne_no_copy', 'There is no review copy for this post.' );
			}
			$info = hsm_ne_review_info( $orig_id, $copy_id );
			if ( $info['original_changed_since_copy'] && empty( $input['force'] ) ) {
				return new WP_Error( 'ne_original_changed', 'The live post was edited after the review copy was made. Publishing would overwrite those edits. Check, then retry with force: true.' );
			}
			$copy  = get_post( $copy_id );
			$title = preg_replace( '/^\[Review\] /', '', $copy->post_title );
			$tree  = html_sections_mcp_read_tree( $copy_id );
			if ( $copy->post_content !== $orig->post_content || $title !== $orig->post_title ) {
				$upd = wp_update_post( wp_slash( array( 'ID' => $orig_id, 'post_title' => $title, 'post_content' => $copy->post_content ) ), true );
				if ( is_wp_error( $upd ) ) {
					return $upd;
				}
			}
			if ( $tree || '' !== (string) get_post_meta( $orig_id, '_elementor_data', true ) ) {
				$document = \Elementor\Plugin::$instance->documents->get( $orig_id, false );
				if ( ! $document || false === $document->save( array( 'elements' => $tree ) ) ) {
					return new WP_Error( 'ne_save_failed', 'Elementor refused to save the document.' );
				}
			}
			$settings = get_post_meta( $copy_id, '_elementor_page_settings', true );
			if ( is_array( $settings ) ) {
				update_post_meta( $orig_id, '_elementor_page_settings', wp_slash( $settings ) );
			}
			$same = hash( 'sha256', wp_json_encode( html_sections_mcp_read_tree( $orig_id ) ) ) === hash( 'sha256', wp_json_encode( $tree ) );
			wp_trash_post( $copy_id );
			delete_post_meta( $orig_id, '_hsm_ne_review_copy' );
			if ( function_exists( 'clean_post_cache' ) ) {
				clean_post_cache( $orig_id );
			}
			return array(
				'post_id'   => $orig_id,
				'published' => true,
				'verified'  => $same,
				'live_url'  => get_permalink( $orig_id ),
			);
	}
	return new WP_Error( 'ne_bad_action', 'Unknown action.' );
}

function hsm_ne_base_hash( $post_id ) {
	$p = get_post( $post_id );
	return hash( 'sha256', (string) get_post_meta( $post_id, '_elementor_data', true ) . "\0" . $p->post_title . "\0" . $p->post_content );
}

/* Edit the WordPress title and body (block editor content) of a post, page or review copy. */
add_action(
	'wp_abilities_api_init',
	static function () {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		hsm_ne_register(
			'native-elementor/post-content',
			'Read or edit post title and body content',
			'For posts and pages whose body is normal WordPress (block editor) content rather than Elementor elements. Without operations: returns title and raw content. Operations, applied in order and saved once with wp_update_post (creates a revision): "set_title" (value); "replace_text" (field "content" or "title", old, new; old must occur exactly once). If any operation fails nothing is saved. Use on a review copy, not on live posts, unless told otherwise.',
			array(
				'post_id'    => array( 'type' => 'integer', 'minimum' => 1 ),
				'operations' => array(
					'type'     => 'array',
					'maxItems' => 50,
					'items'    => array(
						'type'                 => 'object',
						'properties'           => array(
							'action' => array( 'type' => 'string', 'enum' => array( 'set_title', 'replace_text' ) ),
							'field'  => array( 'type' => 'string', 'enum' => array( 'content', 'title' ) ),
							'old'    => array( 'type' => 'string' ),
							'new'    => array( 'type' => 'string' ),
							'value'  => array( 'type' => 'string' ),
						),
						'required'             => array( 'action' ),
						'additionalProperties' => false,
					),
				),
			),
			array( 'post_id' ),
			'hsm_ne_post_content',
			false,
			static function () {
				return current_user_can( 'edit_posts' ) && current_user_can( 'unfiltered_html' );
			}
		);
	}
);

function hsm_ne_post_content( $input ) {
	$post_id = (int) $input['post_id'];
	$post    = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'ne_not_found', 'Post not found.' );
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'ne_forbidden', 'You cannot edit this post.' );
	}
	$f = array( 'title' => $post->post_title, 'content' => $post->post_content );
	if ( ! empty( $input['operations'] ) ) {
		foreach ( $input['operations'] as $n => $op ) {
			if ( 'set_title' === $op['action'] ) {
				if ( ! isset( $op['value'] ) || '' === trim( $op['value'] ) ) {
					return new WP_Error( 'ne_bad_op', "Operation $n: set_title needs value. Nothing was saved." );
				}
				$f['title'] = $op['value'];
				continue;
			}
			$field = isset( $op['field'] ) ? $op['field'] : 'content';
			if ( ! isset( $op['old'], $op['new'] ) || '' === $op['old'] ) {
				return new WP_Error( 'ne_bad_op', "Operation $n: replace_text needs old and new. Nothing was saved." );
			}
			$count = substr_count( $f[ $field ], $op['old'] );
			if ( 1 !== $count ) {
				return new WP_Error( 'ne_ambiguous', "Operation $n: old text occurs $count times in $field; it must occur exactly once. Nothing was saved." );
			}
			$f[ $field ] = str_replace( $op['old'], $op['new'], $f[ $field ] );
		}
		$r = wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_title' => $f['title'], 'post_content' => $f['content'] ) ), true );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		clean_post_cache( $post_id );
		$post = get_post( $post_id );
	}
	return array(
		'post_id' => $post_id,
		'status'  => $post->post_status,
		'title'   => $post->post_title,
		'content' => $post->post_content,
		'saved_exact' => empty( $input['operations'] ) ? null : ( $post->post_content === $f['content'] && $post->post_title === $f['title'] ),
	);
}
