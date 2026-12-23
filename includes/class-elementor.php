<?php
defined( 'ABSPATH' ) || exit;

/** Lecture des réglages et du contenu Elementor. */
class AWP_Elementor {

	public static function active() {
		return defined( 'ELEMENTOR_VERSION' ) && class_exists( '\Elementor\Plugin' );
	}

	/** Réglages d'Elementor que l'on sait vérifier et corriger. */
	public static function settings() {
		return array(
			'css_print'   => array( 'option' => 'elementor_css_print_method', 'default' => 'external', 'good' => 'external', 'label' => 'CSS dans des fichiers séparés', 'why' => 'Les styles sont gardés par le navigateur au lieu d\'être renvoyés avec chaque page.', 'safe' => true ),
			'cache'       => array( 'option' => 'elementor_element_cache_ttl', 'default' => '', 'bad' => 'disable', 'good' => '24', 'label' => 'Cache des éléments Elementor', 'why' => 'Elementor garde le résultat de chaque bloc au lieu de le recalculer à chaque visite.', 'safe' => true ),
			'images'      => array( 'option' => 'elementor_optimized_image_loading', 'default' => '1', 'good' => '1', 'label' => 'Chargement optimisé des images', 'why' => 'L\'image principale passe en priorité, les autres attendent le défilement.', 'safe' => true ),
			'backgrounds' => array( 'option' => 'elementor_lazy_load_background_images', 'default' => '1', 'good' => '1', 'label' => 'Images de fond au défilement', 'why' => 'Les images de fond situées plus bas ne ralentissent plus l\'arrivée sur la page.', 'safe' => true ),
			'gutenberg'   => array( 'option' => 'elementor_optimized_gutenberg_loading', 'default' => '1', 'good' => '1', 'label' => 'Fichiers Gutenberg inutiles retirés', 'why' => 'Les styles de l\'éditeur de blocs ne sont plus chargés sur les pages qui n\'en ont pas besoin.', 'safe' => true ),
			'fonts_local' => array( 'option' => 'elementor_local_google_fonts', 'default' => '0', 'good' => '1', 'label' => 'Google Fonts hébergées chez vous', 'why' => 'Évite une connexion à Google, et le transfert d\'adresses IP que cela implique.', 'safe' => true ),
			'font_swap'   => array( 'option' => 'elementor_font_display', 'default' => 'auto', 'good' => 'swap', 'label' => 'Texte affiché sans attendre la police', 'why' => 'Le visiteur lit tout de suite, même si la police arrive plus tard.', 'safe' => true ),
			'icons'       => array( 'feature' => 'e_font_icon_svg', 'good' => 'active', 'label' => 'Icônes intégrées en SVG', 'why' => 'Évite de charger toute la bibliothèque Font Awesome pour quelques icônes. Vérifiez vos icônes ensuite.', 'safe' => false ),
			'markup'      => array( 'feature' => 'e_optimized_markup', 'good' => 'active', 'label' => 'Balisage HTML allégé', 'why' => 'Réduit le nombre d\'éléments de la page. Si vous avez du CSS personnalisé, vérifiez l\'affichage ensuite.', 'safe' => false ),
		);
	}

	private static function feature( $name ) {
		$manager = \Elementor\Plugin::$instance->experiments ?? null;
		if ( ! $manager || ! $manager->get_features( $name ) ) {
			return null;
		}
		return (bool) $manager->is_feature_active( $name );
	}

	/** Liste des réglages avec leur état actuel. Un réglage absent de cette version est ignoré. */
	public static function status() {
		$out = array();
		if ( ! self::active() ) {
			return $out;
		}
		foreach ( self::settings() as $key => $def ) {
			if ( isset( $def['feature'] ) ) {
				$ok = self::feature( $def['feature'] );
				if ( null === $ok ) {
					continue;
				}
			} else {
				$value = (string) get_option( $def['option'], $def['default'] );
				$ok    = isset( $def['bad'] ) ? $value !== $def['bad'] : $value === $def['good'];
			}
			$out[ $key ] = array( 'ok' => $ok, 'label' => $def['label'], 'why' => $def['why'], 'safe' => $def['safe'] );
		}
		return $out;
	}

	public static function fix( $key ) {
		$def = self::settings()[ $key ] ?? null;
		if ( ! $def || ! self::active() ) {
			return false;
		}
		$name = isset( $def['feature'] ) ? 'elementor_experiment-' . $def['feature'] : $def['option'];
		AWP_Settings::change_option( $name, $def['good'], 'Elementor : ' . $def['label'] );
		self::clear_cache();
		return true;
	}

	public static function clear_cache() {
		if ( self::active() && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
	}

	/** Contenus publiés construits avec Elementor. */
	public static function page_ids( $limit = 200 ) {
		return get_posts( array(
			'post_type'      => array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) ),
			'post_status'    => 'publish',
			'posts_per_page' => $limit,
			'meta_key'       => '_elementor_edit_mode',
			'meta_value'     => 'builder',
			'orderby'        => 'modified',
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );
	}

	/** Compte ce que contient une page : éléments, profondeur, widgets, points d'attention. */
	public static function inspect( $id ) {
		$raw  = get_post_meta( $id, '_elementor_data', true );
		$data = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		$r    = array( 'id' => (int) $id, 'title' => get_the_title( $id ), 'url' => get_permalink( $id ), 'edit' => admin_url( 'post.php?post=' . (int) $id . '&action=elementor' ), 'elements' => 0, 'depth' => 0, 'widgets' => array(), 'sections' => 0, 'containers' => 0, 'videos' => 0, 'animations' => 0, 'bg_videos' => 0, 'sliders' => 0, 'size' => is_string( $raw ) ? strlen( $raw ) : 0 );
		if ( is_array( $data ) ) {
			self::walk( $data, 1, $r );
		}
		arsort( $r['widgets'] );
		return $r;
	}

	private static function walk( array $elements, $depth, array &$r ) {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$r['elements']++;
			$r['depth'] = max( $r['depth'], $depth );
			$type       = $el['elType'] ?? '';
			$set        = is_array( $el['settings'] ?? null ) ? $el['settings'] : array();
			if ( 'section' === $type ) {
				$r['sections']++;
			} elseif ( 'container' === $type ) {
				$r['containers']++;
			} elseif ( 'widget' === $type ) {
				$name                    = (string) ( $el['widgetType'] ?? '?' );
				$r['widgets'][ $name ] = ( $r['widgets'][ $name ] ?? 0 ) + 1;
				if ( 'video' === $name && 'hosted' !== ( $set['video_type'] ?? 'youtube' ) && 'yes' !== ( $set['lazy_load'] ?? '' ) ) {
					$r['videos']++;
				}
				if ( preg_match( '/carousel|slider|slides/i', $name ) ) {
					$r['sliders']++;
				}
			}
			if ( ! empty( $set['_animation'] ) || ! empty( $set['animation'] ) || 'yes' === ( $set['motion_fx_motion_fx_scrolling'] ?? '' ) ) {
				$r['animations']++;
			}
			if ( 'video' === ( $set['background_background'] ?? '' ) ) {
				$r['bg_videos']++;
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				self::walk( $el['elements'], $depth + 1, $r );
			}
		}
	}

	/** Pages les plus lourdes d'abord. */
	public static function pages() {
		$rows = array_map( array( __CLASS__, 'inspect' ), self::page_ids() );
		usort( $rows, function ( $a, $b ) {
			return $b['elements'] - $a['elements'];
		} );
		foreach ( $rows as &$row ) {
			$row['widget_total'] = array_sum( $row['widgets'] );
			$row['widgets']      = array_slice( $row['widgets'], 0, 6, true );
		}
		return array_slice( $rows, 0, 50 );
	}
}
