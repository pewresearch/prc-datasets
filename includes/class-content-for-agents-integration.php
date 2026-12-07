<?php
/**
 * Content for Agents integration.
 *
 * @package PRC\Platform\Datasets
 */

namespace PRC\Platform\Datasets;

use PRC\Platform\Llms_Txt\Llms_Txt_Cache_Invalidator;

/**
 * Add assigned datasets to document frontmatter, and refresh documents when a dataset changes.
 */
class Content_For_Agents_Integration {

	/**
	 * Constructor.
	 *
	 * @param Loader $loader Loader instance.
	 */
	public function __construct( $loader ) {
		$loader->add_filter( 'content_for_agents_frontmatter', $this, 'add_datasets_to_frontmatter', 10, 2 );
		$loader->add_action( 'save_post_' . Content_Type::$post_object_name, $this, 'dataset_saved', 100, 2 );
		$loader->add_action( 'wp_trash_post', $this, 'dataset_removed' );
		$loader->add_action( 'before_delete_post', $this, 'dataset_removed' );
		$loader->add_action( 'created_term', $this, 'term_changed', 10, 3 );
		$loader->add_action( 'edited_term', $this, 'term_changed', 10, 3 );
		$loader->add_action( 'pre_delete_term', $this, 'term_being_deleted', 10, 2 );
		$loader->add_action( 'deleted_term', $this, 'term_changed', 10, 3 );
	}

	/**
	 * Add dataset names and URLs when the post has dataset terms.
	 *
	 * @hook content_for_agents_frontmatter
	 *
	 * @param array<string, mixed> $data Frontmatter data.
	 * @param \WP_Post             $post Post being converted.
	 * @return array<string, mixed>
	 */
	public function add_datasets_to_frontmatter( array $data, \WP_Post $post ): array {
		if ( ! taxonomy_exists( Content_Type::$taxonomy_object_name ) ) {
			return $data;
		}

		$terms = wp_get_post_terms( $post->ID, Content_Type::$taxonomy_object_name );
		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return $data;
		}

		$datasets = array();
		foreach ( $terms as $term ) {
			$url = get_term_link( $term );
			if ( is_wp_error( $url ) ) {
				continue;
			}
			$datasets[] = array(
				'name' => html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'url'  => $url,
			);
		}

		if ( ! empty( $datasets ) ) {
			$data['datasets'] = $datasets;
		}

		return $data;
	}

	/**
	 * Refresh documents assigned a saved dataset.
	 *
	 * @hook save_post_dataset 100
	 *
	 * @param int      $post_id Saved post ID.
	 * @param \WP_Post $post    Saved post.
	 */
	public function dataset_saved( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$this->purge_for_dataset( $post->ID );
	}

	/**
	 * Refresh documents while a removed dataset's term relationship still exists.
	 *
	 * @hook wp_trash_post
	 * @hook before_delete_post
	 *
	 * @param int $post_id Post ID.
	 */
	public function dataset_removed( int $post_id ): void {
		if ( get_post_type( $post_id ) === Content_Type::$post_object_name ) {
			$this->purge_for_dataset( $post_id );
		}
	}

	/**
	 * A renamed dataset term changes frontmatter and the agent index.
	 *
	 * @hook created_term
	 * @hook edited_term
	 * @hook deleted_term
	 *
	 * @param int    $term_id  Changed term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 */
	public function term_changed( int $term_id, int $tt_id, string $taxonomy ): void {
		unset( $tt_id );
		$this->purge_term_documents( $term_id, $taxonomy );
	}

	/**
	 * Refresh documents before the term's relationships are removed.
	 *
	 * @hook pre_delete_term
	 *
	 * @param int    $term_id  Term being deleted.
	 * @param string $taxonomy Taxonomy slug.
	 */
	public function term_being_deleted( int $term_id, string $taxonomy ): void {
		$this->purge_term_documents( $term_id, $taxonomy );
	}

	/**
	 * Refresh documents assigned the term linked to a dataset.
	 *
	 * @param int $dataset_id Dataset post ID.
	 */
	private function purge_for_dataset( int $dataset_id ): void {
		if ( ! function_exists( 'PRC\Primitives\TDS\get_related_term' ) ) {
			return;
		}
		$term = \PRC\Primitives\TDS\get_related_term( $dataset_id );
		if ( $term instanceof \WP_Term ) {
			$this->purge_term_documents( (int) $term->term_id, $term->taxonomy );
		}
	}

	/**
	 * Refresh documents assigned a dataset term, and the agent index.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy slug.
	 */
	private function purge_term_documents( int $term_id, string $taxonomy ): void {
		if ( $term_id <= 0 || Content_Type::$taxonomy_object_name !== $taxonomy ) {
			return;
		}

		if ( class_exists( Llms_Txt_Cache_Invalidator::class ) ) {
			Llms_Txt_Cache_Invalidator::purge_cache();
		}

		// The base plugin batches related-document purges through VIP Cron Control.
		do_action(
			'content_for_agents_purge_related_documents',
			array(
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The base plugin queries IDs in batches of 100.
				'tax_query' => array(
					array(
						'taxonomy'         => $taxonomy,
						'terms'            => array( $term_id ),
						'include_children' => false,
					),
				),
			)
		);
	}
}
