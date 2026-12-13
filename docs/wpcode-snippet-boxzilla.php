<?php
/**
 * Snippet WPCode — « MCP Fenêtres Boxzilla »
 *
 * Boxzilla range ses fenêtres (popups) dans un type de contenu sans API REST (boxzilla-box).
 * Ce code ajoute trois routes réservées aux administrateurs autorisés à écrire du HTML non filtré
 * (manage_options + unfiltered_html) :
 *
 *   GET  /wp-json/wpmcp/v1/boxzilla/boxes
 *        fenêtres (hors corbeille) : id, titre, statut, date de modification, sha256
 *   GET  /wp-json/wpmcp/v1/boxzilla/boxes/<id>
 *        une fenêtre : en plus, contenu (HTML brut) et réglages d'affichage (lecture seule)
 *   POST /wp-json/wpmcp/v1/boxzilla/boxes/<id>
 *        corps JSON : { "sha256_actuel": "…", "titre": "…", "contenu": "…", "statut": "publish|draft" }
 *        (titre, contenu, statut : au moins un). Modifie une fenêtre EXISTANTE. Refusé si elle a
 *        changé depuis la lecture (empreinte), si elle est à la corbeille ou si le statut demandé
 *        n'est ni « publish » ni « draft ». Ni création ni suppression ; règles d'affichage,
 *        position et apparence inchangées.
 *
 * Après une modification, le cache de pages est vidé quand WP Super Cache est présent
 * (wp_cache_clear_cache), car les pages en cache contiennent la fenêtre.
 * Empreinte : sha256 de wp_json_encode( [ titre, statut, contenu ] ).
 *
 * WPCode : Code Snippets → Ajouter un snippet → « Ajouter votre code personnalisé (nouveau
 * snippet) » → type « Extrait PHP » → coller ce code SANS la balise <?php → Insertion :
 * « Exécuter partout » → Activer → Enregistrer. Le désactiver coupe l'accès aux fenêtres.
 */
add_action( 'rest_api_init', function () {
	$allowed = function () {
		return current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' );
	};

	$sha = function ( $post ) {
		return hash( 'sha256', (string) wp_json_encode( array( (string) $post->post_title, (string) $post->post_status, (string) $post->post_content ) ) );
	};

	$load = function ( $id ) {
		if ( ! post_type_exists( 'boxzilla-box' ) ) {
			return new WP_Error( 'boxzilla_absent', "Boxzilla n'est pas actif sur ce site.", array( 'status' => 503 ) );
		}
		$post = get_post( (int) $id );
		if ( ! $post || 'boxzilla-box' !== $post->post_type || 'trash' === $post->post_status ) {
			return new WP_Error( 'fenetre_introuvable', "Fenêtre {$id} introuvable.", array( 'status' => 404 ) );
		}
		return $post;
	};

	$brief = function ( $post ) use ( $sha ) {
		return array(
			'id'      => (int) $post->ID,
			'titre'   => (string) $post->post_title,
			'statut'  => (string) $post->post_status,
			'modifie' => (string) $post->post_modified,
			'sha256'  => $sha( $post ),
		);
	};

	$full = function ( $post ) use ( $brief ) {
		$options = get_post_meta( $post->ID, 'boxzilla_options', true );
		return $brief( $post ) + array(
			'contenu'  => (string) $post->post_content,
			'reglages' => is_array( $options ) ? $options : array(),
		);
	};

	register_rest_route( 'wpmcp/v1', '/boxzilla/boxes', array(
		'methods'             => 'GET',
		'permission_callback' => $allowed,
		'callback'            => function () use ( $brief ) {
			if ( ! post_type_exists( 'boxzilla-box' ) ) {
				return new WP_Error( 'boxzilla_absent', "Boxzilla n'est pas actif sur ce site.", array( 'status' => 503 ) );
			}
			$posts = get_posts( array(
				'post_type'      => 'boxzilla-box',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => 100,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			) );
			return array_map( $brief, $posts );
		},
	) );

	register_rest_route( 'wpmcp/v1', '/boxzilla/boxes/(?P<id>\d+)', array(
		array(
			'methods'             => 'GET',
			'permission_callback' => $allowed,
			'callback'            => function ( WP_REST_Request $request ) use ( $load, $full ) {
				$post = $load( $request['id'] );
				return is_wp_error( $post ) ? $post : $full( $post );
			},
		),
		array(
			'methods'             => 'POST',
			'permission_callback' => function ( WP_REST_Request $request ) use ( $allowed ) {
				return $allowed() && current_user_can( 'edit_post', (int) $request['id'] );
			},
			'callback'            => function ( WP_REST_Request $request ) use ( $load, $full, $sha ) {
				$post = $load( $request['id'] );
				if ( is_wp_error( $post ) ) {
					return $post;
				}
				$body = (array) $request->get_json_params();
				if ( empty( $body['sha256_actuel'] ) || ! hash_equals( $sha( $post ), (string) $body['sha256_actuel'] ) ) {
					return new WP_Error( 'modifie_entre_temps', 'La fenêtre a changé depuis la lecture : relire puis recommencer.', array( 'status' => 409 ) );
				}
				$update = array( 'ID' => (int) $post->ID );
				if ( isset( $body['titre'] ) ) {
					if ( ! is_string( $body['titre'] ) || '' === trim( $body['titre'] ) ) {
						return new WP_Error( 'parametre', 'Titre vide ou non textuel.', array( 'status' => 400 ) );
					}
					$update['post_title'] = $body['titre'];
				}
				if ( isset( $body['contenu'] ) ) {
					if ( ! is_string( $body['contenu'] ) ) {
						return new WP_Error( 'parametre', 'Contenu non textuel.', array( 'status' => 400 ) );
					}
					$update['post_content'] = $body['contenu'];
				}
				if ( isset( $body['statut'] ) ) {
					if ( ! in_array( $body['statut'], array( 'publish', 'draft' ), true ) ) {
						return new WP_Error( 'parametre', 'Statut : publish ou draft.', array( 'status' => 400 ) );
					}
					$update['post_status'] = $body['statut'];
				}
				if ( 1 === count( $update ) ) {
					return new WP_Error( 'parametre', 'Rien à modifier (titre, contenu ou statut).', array( 'status' => 400 ) );
				}
				$saved = wp_update_post( wp_slash( $update ), true );
				if ( is_wp_error( $saved ) ) {
					return new WP_Error( 'enregistrement_refuse', 'WordPress a refusé l\'enregistrement : ' . $saved->get_error_code(), array( 'status' => 500 ) );
				}
				$cache = false;
				if ( function_exists( 'wp_cache_clear_cache' ) ) {
					wp_cache_clear_cache();
					$cache = true;
				}
				clean_post_cache( (int) $post->ID );
				return $full( get_post( (int) $post->ID ) ) + array( 'cache_vide' => $cache );
			},
		),
	) );
} );
