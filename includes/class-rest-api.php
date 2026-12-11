<?php
/**
 * The REST API for the datasets.
 *
 * @package PRC\Platform\Datasets
 */

namespace PRC\Platform\Datasets;

use PRC\Platform\User_Accounts\Downloads\Download_Source;
use PRC\Platform\User_Accounts\Downloads\Downloads;
use PRC\Platform\User_Accounts\Profiles\ATP_Source;
use PRC\Platform\User_Accounts\Profiles\ATP_Terms;
use WP_REST_Request;
use WP_Error;

/**
 * The REST API for the datasets.
 *
 * @package PRC\Platform\Datasets
 */
class Rest_API {
	/**
	 * The loader.
	 *
	 * @var Loader
	 */
	protected $loader;

	/**
	 * The constructor.
	 *
	 * @param Loader $loader The loader.
	 */
	public function __construct( $loader ) {
		$this->loader = $loader;
		$this->init();
	}

	/**
	 * Initialize the REST API.
	 */
	public function init() {
		$this->loader->add_action( 'rest_api_init', $this, 'register_dataset_endpoints' );
		$this->loader->add_action( 'updated_post_meta', $this, 'maybe_invalidate_stats_on_meta_change', 10, 4 );
		$this->loader->add_action( 'added_post_meta', $this, 'maybe_invalidate_stats_on_meta_change', 10, 4 );
		$this->loader->add_action( 'deleted_post_meta', $this, 'maybe_invalidate_stats_on_meta_delete', 10, 4 );
		$this->loader->add_action( 'updated_post_meta', $this, 'maybe_protect_download_attachment', 10, 4 );
		$this->loader->add_action( 'added_post_meta', $this, 'maybe_protect_download_attachment', 10, 4 );
		$this->loader->add_filter( 'prc_user_accounts_can_grant_protected_file', $this, 'maybe_require_atp', 10, 4 );
	}

	/**
	 * Enforce per-IP rate limiting for dataset download endpoints.
	 *
	 * @param string $endpoint_key Unique key for this endpoint bucket.
	 * @return true|WP_Error
	 */
	private function enforce_ip_rate_limit( string $endpoint_key ) {
		if ( ! function_exists( '\\PRC\\Platform\\rate_limit_hit' ) ) {
			return true;
		}

		$ip = function_exists( '\\PRC\\Platform\\get_client_ip' )
			? \PRC\Platform\get_client_ip()
			: '';

		if ( '' === $ip ) {
			return true;
		}

		if ( \PRC\Platform\rate_limit_hit(
			'datasets_' . $endpoint_key . '_' . md5( $ip ),
			30,
			MINUTE_IN_SECONDS,
			'prc_datasets_throttle'
		) ) {
			return new WP_Error(
				'rate_limited',
				'Too many requests. Please try again later.',
				array( 'status' => 429 )
			);
		}

		return true;
	}

	/**
	 * Register dataset REST routes.
	 *
	 * @hook rest_api_init
	 */
	public function register_dataset_endpoints() {
		register_rest_route(
			'prc-api/v3',
			'datasets/get-download',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restfully_download_dataset' ),
				'args'                => array(
					'dataset_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'prc-api/v3',
			'datasets/check-atp',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restfully_check_atp_acceptance' ),
				'args'                => array(),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'prc-api/v3',
			'datasets/accept-atp',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restfully_accept_atp' ),
				'args'                => array(),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'prc-api/v3',
			'datasets/log-download',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restfully_log_download' ),
				'args'                => array(
					'dataset_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'prc-api/v3',
			'datasets/download-stats',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'restfully_get_download_stats' ),
				'args'                => array(
					'dataset_id' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
				'permission_callback' => function () {
					return current_user_can( 'edit_posts' );
				},
			)
		);
		register_rest_route(
			'prc-api/v3',
			'datasets/audiences',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'restfully_list_audiences' ),
					'args'                => array(
						'dataset_id' => array(
							'required' => true,
							'type'     => 'integer',
						),
					),
					'permission_callback' => array( $this, 'can_edit_dataset_from_request' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'restfully_delete_audience' ),
					'args'                => array(
						'dataset_id'   => array(
							'required' => true,
							'type'     => 'integer',
						),
						'verification' => array(
							'required' => false,
							'type'     => 'string',
						),
						'key'          => array(
							'required' => false,
							'type'     => 'string',
						),
					),
					'permission_callback' => array( $this, 'can_edit_dataset_from_request' ),
				),
			)
		);
		register_rest_route(
			'prc-api/v3',
			'datasets/build-audience',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restfully_build_audience' ),
				'args'                => array(
					'dataset_id'   => array(
						'required' => true,
						'type'     => 'integer',
					),
					'verification' => array(
						'required' => false,
						'type'     => 'string',
						'default'  => 'verified',
					),
				),
				'permission_callback' => array( $this, 'can_edit_dataset_from_request' ),
			)
		);
		register_rest_route(
			'prc-api/v3',
			'datasets/audience-jobs/(?P<job_id>ds_[a-z0-9]{13,32})',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'restfully_get_audience_job' ),
				'args'                => array(
					'job_id' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
				'permission_callback' => array( $this, 'can_access_audience_job' ),
			)
		);
	}

	/**
	 * Whether the current user can edit the dataset named in the request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function can_edit_dataset_from_request( $request ): bool {
		$dataset_id = (int) $request->get_param( 'dataset_id' );
		return $dataset_id > 0 && current_user_can( 'edit_post', $dataset_id );
	}

	/**
	 * GET datasets/audiences
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restfully_list_audiences( $request ) {
		$dataset_id = (int) $request->get_param( 'dataset_id' );
		$post       = get_post( $dataset_id );
		if ( ! $post || Content_Type::$post_object_name !== $post->post_type ) {
			return new \WP_Error(
				'invalid_dataset',
				'Dataset not found.',
				array( 'status' => 404 )
			);
		}

		return rest_ensure_response( Audience_Service::list_for_dataset( $dataset_id ) );
	}

	/**
	 * POST datasets/build-audience — start an async audience job.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restfully_build_audience( $request ) {
		$dataset_id         = (int) $request->get_param( 'dataset_id' );
		$verification_param = $request->get_param( 'verification' );
		$verification       = (string) ( $verification_param ? $verification_param : 'verified' );

		$result = Audience_Service::start_job( $dataset_id, $verification );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $result, 202 );
	}

	/**
	 * GET datasets/audience-jobs/{job_id}
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restfully_get_audience_job( $request ) {
		if ( ! class_exists( '\PRC\Platform\Email_Builder\Audience_Job' ) ) {
			return new \WP_Error(
				'missing_email_builder',
				'Email Builder is required to poll dataset audience jobs.',
				array( 'status' => 500 )
			);
		}

		$view = \PRC\Platform\Email_Builder\Audience_Job::status( (string) $request['job_id'] );
		if ( is_wp_error( $view ) ) {
			return $view;
		}

		return rest_ensure_response( $view );
	}

	/**
	 * Whether the current user can poll the named dataset audience job.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function can_access_audience_job( $request ): bool {
		if ( ! class_exists( '\PRC\Platform\Email_Builder\Audience_Job' ) ) {
			return false;
		}
		$job = get_option(
			\PRC\Platform\Email_Builder\Audience_Job::job_option_key( (string) $request['job_id'] ),
			null
		);
		if ( ! is_array( $job ) ) {
			return current_user_can( 'edit_posts' );
		}

		return \PRC\Platform\Email_Builder\Audience_Job::current_user_can_access( $job );
	}

	/**
	 * DELETE datasets/audiences
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restfully_delete_audience( $request ) {
		$dataset_id   = (int) $request->get_param( 'dataset_id' );
		$verification = $request->get_param( 'verification' );
		$key          = $request->get_param( 'key' );

		if ( empty( $verification ) && empty( $key ) ) {
			return new \WP_Error(
				'missing_audience_identity',
				'Provide verification or key.',
				array( 'status' => 400 )
			);
		}

		$result = Audience_Service::delete(
			$dataset_id,
			is_string( $verification ) ? $verification : null,
			is_string( $key ) ? $key : null
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( $result );
	}

	/**
	 * Resolve the download file URL for a dataset.
	 *
	 * Looks up the media library attachment, then the legacy dataset_download_url meta.
	 * When $record_unavailable is true, stamps or clears `_download_unavailable` meta.
	 *
	 * @param int  $dataset_id         Dataset post ID.
	 * @param bool $record_unavailable Whether to stamp/clear download-unavailable meta.
	 * @return array{file_url: string, attachment_id: int|null}|WP_Error
	 */
	public static function resolve_download_file_url( int $dataset_id, bool $record_unavailable = false ) {
		$attachment_id = get_post_meta( $dataset_id, Content_Type::$download_meta_key, true );
		$attachment_id = $attachment_id ? (int) $attachment_id : null;
		$file_url      = null;

		if ( $attachment_id ) {
			$file_url = wp_get_attachment_url( $attachment_id );
		}

		if ( empty( $file_url ) ) {
			$attachment_id = null;
			$file_url      = get_post_meta( $dataset_id, 'dataset_download_url', true );
		}

		if ( empty( $file_url ) || ! is_string( $file_url ) ) {
			if ( $record_unavailable ) {
				update_post_meta( $dataset_id, Content_Type::$download_unavailable_meta_key, true );
			}
			return new WP_Error(
				'datasets/failed-to-get-file-url',
				'Failed to get the file url for the dataset.',
				array( 'status' => 404 )
			);
		}

		if ( $record_unavailable ) {
			delete_post_meta( $dataset_id, Content_Type::$download_unavailable_meta_key );
		}

		return array(
			'file_url'      => $file_url,
			'attachment_id' => $attachment_id,
		);
	}

	/**
	 * Restfully download a dataset.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restfully_download_dataset( WP_REST_Request $request ) {
		$throttled = $this->enforce_ip_rate_limit( 'get_download' );
		if ( is_wp_error( $throttled ) ) {
			return $throttled;
		}

		$authorized = $this->authorize_download( $request );
		if ( is_wp_error( $authorized ) ) {
			return $authorized;
		}
		$id    = $authorized['dataset_id'];
		$uid   = $authorized['uid'];
		$token = $authorized['token'];
		$user  = $authorized['user'];

		$resolved = self::resolve_download_file_url( $id, true );
		if ( is_wp_error( $resolved ) ) {
			return rest_ensure_response( $resolved );
		}

		$file_url      = $resolved['file_url'];
		$attachment_id = $resolved['attachment_id'];

		if ( $attachment_id && class_exists( '\\PRC\\Platform\\User_Accounts\\Protected_Files' ) ) {
			\PRC\Platform\User_Accounts\Protected_Files::protect( (int) $attachment_id );
			$granted = \PRC\Platform\User_Accounts\Protected_Files::grant_for_user(
				$user,
				(int) $attachment_id,
				array(
					'source'     => 'dataset',
					'dataset_id' => $id,
				)
			);
			if ( is_wp_error( $granted ) ) {
				return $granted;
			}
			$file_url = $granted['file_url'];
		}

		$this->increment_download_total( $id );
		$this->log_monthly_download_count( $id );
		$this->log_dataset_to_user( $uid, $id, $token );
		$this->record_download_log( $uid, $id, false, (int) $attachment_id );
		return rest_ensure_response(
			array(
				'file_url' => $file_url,
			)
		);
	}

	/**
	 * Restfully check the ATP acceptance.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restfully_check_atp_acceptance( WP_REST_Request $request ) {
		$auth = \PRC\Platform\User_Accounts\extract_user_auth_from_request( $request );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		if ( ! class_exists( 'PRC\Platform\User_Accounts\User_Data' ) ) {
			return new WP_Error( 'no_user_accounts', 'User Accounts class not found.', array( 'status' => 400 ) );
		}
		$user = new \PRC\Platform\User_Accounts\User_Data( $auth['uid'], $auth['token'] );
		return rest_ensure_response( $user->check_atp() );
	}

	/**
	 * Restfully accept the ATP.
	 *
	 * The RTDB `atpLegal` write runs first. After it succeeds, the acceptance
	 * is also copied to the reader's Firestore profile when
	 * `user-accounts/atp-write` is on. While `user-accounts/atp-read` is off,
	 * the RTDB write decides the response and the copy never changes it.
	 * While it is on, the gate reads only the copy, so a failed copy is the
	 * response: otherwise the reader would accept and still be refused.
	 *
	 * @param WP_REST_Request $request The request. Optional `dataset_id`: the ATP dataset the reader accepted on.
	 * @return WP_REST_Response|WP_Error
	 */
	public function restfully_accept_atp( WP_REST_Request $request ) {
		$auth = \PRC\Platform\User_Accounts\extract_user_auth_from_request( $request );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		if ( ! class_exists( 'PRC\Platform\User_Accounts\User_Data' ) ) {
			return new WP_Error( 'no_user_accounts', 'User Accounts class not found.', array( 'status' => 400 ) );
		}
		$user     = new \PRC\Platform\User_Accounts\User_Data( $auth['uid'], $auth['token'] );
		$accepted = $user->accept_atp();
		if ( ! is_wp_error( $accepted ) ) {
			$recorded = $this->record_atp_acceptance( $auth['uid'], $auth['token'], $request );
			if ( is_wp_error( $recorded ) ) {
				return $recorded;
			}
		}
		return rest_ensure_response( $accepted );
	}

	/**
	 * Copy an accepted ATP agreement to the reader's Firestore profile, when it is on.
	 *
	 * A no-op while the User Accounts plugin or the `user-accounts/atp-write`
	 * flag is off. ATP_Terms logs every failure and never throws.
	 *
	 * @param string          $uid     Firebase uid from the request headers.
	 * @param string          $token   Firebase ID token from the request headers.
	 * @param WP_REST_Request $request The accept-atp request.
	 * @return true|WP_Error The failure only while `user-accounts/atp-read` is on.
	 */
	private function record_atp_acceptance( string $uid, #[\SensitiveParameter] string $token, WP_REST_Request $request ) {
		if ( ! class_exists( ATP_Terms::class ) || ! ATP_Terms::is_write_enabled() ) {
			return true;
		}

		$recorded = ATP_Terms::record_acceptance( $uid, $token, ATP_Source::Dataset, $this->accepted_atp_dataset_id( $request ) );
		return is_wp_error( $recorded ) && ATP_Terms::is_read_enabled() ? $recorded : true;
	}

	/**
	 * The ATP dataset named by the optional `dataset_id` param, or 0.
	 *
	 * The param only labels the Firestore record. It never gates the
	 * acceptance, so a missing, unreadable, or non-ATP dataset gives 0.
	 *
	 * @param WP_REST_Request $request The accept-atp request.
	 * @return int Dataset post ID, or 0.
	 */
	private function accepted_atp_dataset_id( WP_REST_Request $request ): int {
		$param      = $request->get_param( 'dataset_id' );
		$dataset_id = is_numeric( $param ) ? absint( $param ) : 0;
		if ( $dataset_id < 1 || get_post_type( $dataset_id ) !== Content_Type::$post_object_name ) {
			return 0;
		}
		$readable = is_post_publicly_viewable( $dataset_id ) || current_user_can( 'edit_post', $dataset_id );
		return $readable && get_post_meta( $dataset_id, Content_Type::$atp_legal_key, true ) ? $dataset_id : 0;
	}

	/**
	 * Register rest fields for dataset downloads logger.
	 *
	 * @hook rest_api_init
	 */
	public function register_field() {
		// Provide total downloads as a field on the dataset object.
		register_rest_field(
			Content_Type::$post_object_name,
			'_downloads',
			array(
				'get_callback' => array( $this, 'restfully_get_download_log' ),
				'schema'       => null,
			)
		);
	}

	/**
	 * Get the download log for a dataset object.
	 *
	 * @param mixed $dataset Dataset REST object.
	 * @return array{total: int, log: array, daily: array, new_data_uploaded: string|null, splits: array}
	 */
	public function restfully_get_download_log( $dataset ) {
		$post_id = (int) $dataset['id'];

		return self::get_download_stats( $post_id );
	}

	/**
	 * Restfully log a download for a dataset.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array|WP_Error
	 */
	public function restfully_log_download( WP_REST_Request $request ) {
		$authorized = $this->authorize_download( $request );
		if ( is_wp_error( $authorized ) ) {
			return $authorized;
		}
		$id = $authorized['dataset_id'];

		$return            = array();
		$return['total']   = $this->increment_download_total( $id );
		$return['monthly'] = $this->log_monthly_download_count( $id );
		$return['uid']     = $this->log_dataset_to_user( $authorized['uid'], $id, $authorized['token'] );

		$resolved = self::resolve_download_file_url( $id );
		$this->record_download_log( $authorized['uid'], $id, true, is_wp_error( $resolved ) ? 0 : (int) $resolved['attachment_id'] );

		return $return;
	}

	/**
	 * Gate shared by get-download and log-download.
	 *
	 * Runs before any file URL is resolved or any counter is written. An
	 * unpublished dataset answers 404 like a missing one, so embargoed
	 * dataset IDs cannot be probed.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array{dataset_id: int, uid: string, token: string, user: \PRC\Platform\User_Accounts\User_Data}|WP_Error
	 */
	private function authorize_download( WP_REST_Request $request ) {
		$auth = \PRC\Platform\User_Accounts\extract_user_auth_from_request( $request );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		$id = absint( $request->get_param( 'dataset_id' ) );
		if ( ! $id ) {
			return new WP_Error( 'no_id', 'No dataset ID provided.', array( 'status' => 400 ) );
		}

		$readable = is_post_publicly_viewable( $id ) || current_user_can( 'edit_post', $id );
		if ( get_post_type( $id ) !== Content_Type::$post_object_name || ! $readable ) {
			return new WP_Error(
				'invalid_dataset',
				'Post not found or is not a dataset.',
				array( 'status' => 404 )
			);
		}

		if ( ! class_exists( '\\PRC\\Platform\\User_Accounts\\User_Data' ) ) {
			return new WP_Error( 'no_user_accounts', 'User Accounts class not found.', array( 'status' => 400 ) );
		}

		$user = new \PRC\Platform\User_Accounts\User_Data( $auth['uid'], $auth['token'] );
		if ( is_wp_error( $user->data ) ) {
			return $user->data;
		}

		$atp = $this->maybe_require_atp( true, 0, array( 'dataset_id' => $id ), $user );
		if ( is_wp_error( $atp ) ) {
			return $atp;
		}

		return array(
			'dataset_id' => $id,
			'uid'        => $auth['uid'],
			'token'      => $auth['token'],
			'user'       => $user,
		);
	}

	/**
	 * Get download stats for a dataset (total + yearly/monthly/daily log + optional splits).
	 *
	 * Results are cached in a transient for 24 hours.
	 *
	 * @param int $dataset_id Dataset post ID.
	 * @return array{total: int, log: array, daily: array, new_data_uploaded: string|null, splits: array}
	 */
	public static function get_download_stats( int $dataset_id ): array {
		$cache_key   = 'dataset_downloads_' . $dataset_id;
		$cached_data = get_transient( $cache_key );

		if ( false !== $cached_data && is_array( $cached_data ) && array_key_exists( 'daily', $cached_data ) ) {
			return $cached_data;
		}

		$to_return = array(
			'total'             => (int) get_post_meta( $dataset_id, '_total_downloads', true ),
			'log'               => array(),
			'daily'             => array(),
			'new_data_uploaded' => null,
			'splits'            => array(),
		);

		$start_year   = 2020;
		$current_year = (int) gmdate( 'Y' );
		$years        = range( $start_year, $current_year );

		foreach ( $years as $year ) {
			$meta_key                  = '_downloads_' . $year;
			$month_data                = get_post_meta( $dataset_id, $meta_key, true );
			$to_return['log'][ $year ] = is_array( $month_data ) ? $month_data : array();

			$daily_key                   = Content_Type::get_daily_downloads_meta_key( $year );
			$daily_data                  = get_post_meta( $dataset_id, $daily_key, true );
			$to_return['daily'][ $year ] = is_array( $daily_data ) ? $daily_data : array();
		}

		$new_data_uploaded = get_post_meta( $dataset_id, Content_Type::$new_data_uploaded_meta_key, true );
		if ( is_string( $new_data_uploaded ) && '' !== $new_data_uploaded ) {
			$to_return['new_data_uploaded'] = $new_data_uploaded;
			$to_return['splits']            = self::compute_new_data_splits(
				$to_return['daily'],
				$new_data_uploaded
			);
		}

		set_transient( $cache_key, $to_return, DAY_IN_SECONDS );

		return $to_return;
	}

	/**
	 * Invalidate download-stats cache when new_data_uploaded meta changes.
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 */
	public function maybe_invalidate_stats_on_meta_change( $meta_id, $object_id, $meta_key, $meta_value ): void {
		unset( $meta_id, $meta_value );
		if ( Content_Type::$new_data_uploaded_meta_key !== $meta_key ) {
			return;
		}
		if ( get_post_type( $object_id ) !== Content_Type::$post_object_name ) {
			return;
		}
		self::invalidate_download_stats_cache( $object_id );
	}

	/**
	 * Invalidate download-stats cache when new_data_uploaded meta is deleted.
	 *
	 * @param string[] $meta_ids   Meta IDs.
	 * @param int      $object_id  Post ID.
	 * @param string   $meta_key   Meta key.
	 * @param mixed    $meta_value Meta value.
	 */
	public function maybe_invalidate_stats_on_meta_delete( $meta_ids, $object_id, $meta_key, $meta_value ): void {
		$this->maybe_invalidate_stats_on_meta_change( 0, $object_id, $meta_key, $meta_value );
	}

	/**
	 * Compute before/after download splits for the month containing new_data_uploaded.
	 *
	 * @param array  $daily             Daily bucket map keyed by year => month => day => count.
	 * @param string $new_data_uploaded Site-local mysql datetime string.
	 * @return array<string, array{before: int, after: int, upload_day: string}>
	 */
	public static function compute_new_data_splits( array $daily, string $new_data_uploaded ): array {
		// Parse site-local mysql datetime as calendar components — do not run through
		// strtotime()/wp_date(), which reinterprets the naive string via PHP then site TZ.
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', $new_data_uploaded, $matches ) ) {
			return array();
		}

		$year       = $matches[1];
		$month      = $matches[2];
		$upload_day = $matches[3];
		$month_key  = $year . '-' . $month;

		$days = $daily[ (int) $year ][ $month ] ?? $daily[ $year ][ $month ] ?? null;
		if ( ! is_array( $days ) || empty( $days ) ) {
			return array();
		}

		$before = 0;
		$after  = 0;
		foreach ( $days as $day => $count ) {
			$day_padded = str_pad( (string) $day, 2, '0', STR_PAD_LEFT );
			$count      = (int) $count;
			if ( $day_padded < $upload_day ) {
				$before += $count;
			} else {
				$after += $count;
			}
		}

		return array(
			$month_key => array(
				'before'     => $before,
				'after'      => $after,
				'upload_day' => $upload_day,
			),
		);
	}

	/**
	 * Invalidate the download-stats transient for a dataset.
	 *
	 * @param int|string $dataset_id Dataset post ID.
	 */
	public static function invalidate_download_stats_cache( $dataset_id ): void {
		delete_transient( 'dataset_downloads_' . (int) $dataset_id );
	}

	/**
	 * Restfully get the download stats for a dataset.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array|WP_Error
	 */
	public function restfully_get_download_stats( WP_REST_Request $request ) {

		$dataset_id = $request->get_param( 'dataset_id' );
		if ( ! $dataset_id ) {
			return new WP_Error( 'no_dataset_id', 'No dataset ID provided.', array( 'status' => 400 ) );
		}

		return self::get_download_stats( (int) $dataset_id );
	}
	/**
	 * Increment the total download count for a dataset.
	 *
	 * @param mixed $dataset_id The dataset ID.
	 * @return true|WP_Error
	 */
	public function increment_download_total( $dataset_id ) {
		$total = get_post_meta( $dataset_id, '_total_downloads', true );
		++$total;
		$updated = update_post_meta( $dataset_id, '_total_downloads', $total );

		if ( false !== $updated ) {
			self::invalidate_download_stats_cache( $dataset_id );
			return true;
		} else {
			return new WP_Error( 'datasets/could-not-increment-total', 'Unable to increment download total.', array( 'status' => 500 ) );
		}
	}

	/**
	 * Log a download for a dataset (monthly + optional daily buckets).
	 *
	 * @param mixed $dataset_id The dataset ID.
	 * @return true|WP_Error
	 */
	public function log_monthly_download_count( $dataset_id ) {
		$year     = wp_date( 'Y' );
		$month    = wp_date( 'm' );
		$day      = wp_date( 'd' );
		$meta_key = '_downloads_' . $year;

		$data = get_post_meta( $dataset_id, $meta_key, true );

		if ( ! is_array( $data ) ) {
			$data = array();
		}

		if ( ! array_key_exists( $month, $data ) ) {
			$data[ $month ] = 0;
		}

		$data[ $month ] = (int) $data[ $month ] + 1;

		$updated = update_post_meta( $dataset_id, $meta_key, $data );

		if ( false === $updated ) {
			return new WP_Error( 'datasets/could-not-log-monthly', 'Unable to log monthly download data.', array( 'status' => 500 ) );
		}

		if ( Content_Type::is_day_logging_enabled() ) {
			$daily_key  = Content_Type::get_daily_downloads_meta_key( $year );
			$daily_data = get_post_meta( $dataset_id, $daily_key, true );
			if ( ! is_array( $daily_data ) ) {
				$daily_data = array();
			}
			if ( ! isset( $daily_data[ $month ] ) || ! is_array( $daily_data[ $month ] ) ) {
				$daily_data[ $month ] = array();
			}
			if ( ! array_key_exists( $day, $daily_data[ $month ] ) ) {
				$daily_data[ $month ][ $day ] = 0;
			}
			$daily_data[ $month ][ $day ] = (int) $daily_data[ $month ][ $day ] + 1;

			$daily_updated = update_post_meta( $dataset_id, $daily_key, $daily_data );
			if ( false === $daily_updated ) {
				return new WP_Error( 'datasets/could-not-log-daily', 'Unable to log daily download data.', array( 'status' => 500 ) );
			}
		}

		self::invalidate_download_stats_cache( $dataset_id );

		return true;
	}

	/**
	 * Log a dataset to a user.
	 *
	 * @param mixed       $uid        The user ID.
	 * @param mixed       $dataset_id The dataset ID.
	 * @param string|null $token      Firebase ID token for identity verification.
	 * @return true|WP_Error
	 */
	public function log_dataset_to_user( $uid, $dataset_id, $token = null ) {
		$user = new \PRC\Platform\User_Accounts\User_Data( $uid, $token );

		$existing_data = $user->get_data();
		if ( is_wp_error( $existing_data ) ) {
			return rest_ensure_response( $existing_data );
		}
		$datasets = array_key_exists( 'datasets', $existing_data ) ? $existing_data['datasets'] : array();
		// Check for legacy data and upgrade.
		$upgrade_check = ! array_key_exists( 'v2', $datasets ) && ! empty( $datasets );
		if ( $upgrade_check ) {
			$datasets = array(
				'v1' => $datasets,
				'v2' => array(),
			);
		} elseif ( ! array_key_exists( 'v2', $datasets ) ) {
			$datasets['v2'] = array();
		}

		// Check for existing log, if it doesnt exist, add it, if it does, update the date.
		if ( ! in_array( $dataset_id, $datasets['v2'] ) ) {
			$datasets['v2'][ $dataset_id ] = array(
				'date'  => current_time( 'mysql' ),
				'url'   => get_permalink( $dataset_id ),
				'title' => get_the_title( $dataset_id ),
			);
		} else {
			$datasets['v2'][ $dataset_id ]['date'] = current_time( 'mysql' );
		}

		$new_datasets = $datasets;

		// Patch directly onto the user root, we replace datasets every time. In the future we could add a transformer to the get function that will get the titles and such so replacing is best.
		return $user->patch_data( $new_datasets, 'datasets' );
	}

	/**
	 * Add a granted dataset download to the per-user Firestore log, when it is on.
	 *
	 * A no-op while the User Accounts plugin or the `user-accounts/download-log`
	 * flag is off. The log never changes the download result.
	 *
	 * @param string $uid           Verified Firebase uid.
	 * @param int    $dataset_id    Dataset post ID.
	 * @param bool   $log_route     True for log-download, false for get-download.
	 * @param int    $attachment_id Attachment ID, 0 for a legacy external URL.
	 * @return void
	 */
	private function record_download_log( string $uid, int $dataset_id, bool $log_route, int $attachment_id ): void {
		if ( ! class_exists( Downloads::class ) ) {
			return;
		}

		Downloads::record_dataset(
			$uid,
			$log_route ? Download_Source::Dataset_Log : Download_Source::Dataset_Download,
			$dataset_id,
			$attachment_id,
			(bool) get_post_meta( $dataset_id, Content_Type::$atp_legal_key, true )
		);
	}

	/**
	 * Mark a dataset download attachment as protected when editors attach it.
	 *
	 * @param int    $meta_id    Meta row ID.
	 * @param int    $post_id    Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 */
	public function maybe_protect_download_attachment( $meta_id, $post_id, $meta_key, $meta_value ): void {
		unset( $meta_id );
		if ( Content_Type::$download_meta_key !== $meta_key ) {
			return;
		}
		if ( get_post_type( $post_id ) !== Content_Type::$post_object_name ) {
			return;
		}
		if ( ! class_exists( '\\PRC\\Platform\\User_Accounts\\Protected_Files' ) ) {
			return;
		}
		$attachment_id = absint( $meta_value );
		if ( $attachment_id < 1 ) {
			return;
		}
		\PRC\Platform\User_Accounts\Protected_Files::protect( $attachment_id );
	}

	/**
	 * Extra grant gate: ATP datasets require acceptance on the Firebase user.
	 *
	 * The acceptance comes from User_Data::check_atp(): RTDB `atpLegal`, or
	 * only `legal.atp` in the Firestore profile while `user-accounts/atp-read`
	 * is on.
	 *
	 * @param true|WP_Error $allowed        Current grant decision.
	 * @param int           $attachment_id  Attachment ID.
	 * @param array         $context        Grant context.
	 * @param mixed         $user           Authenticated User_Data instance.
	 * @return true|WP_Error
	 */
	public function maybe_require_atp( $allowed, $attachment_id, $context, $user ) {
		if ( is_wp_error( $allowed ) || true !== $allowed ) {
			return $allowed;
		}
		$dataset_id = isset( $context['dataset_id'] ) ? absint( $context['dataset_id'] ) : 0;
		if ( $dataset_id < 1 ) {
			$dataset_id = $this->atp_dataset_id_for_attachment( (int) $attachment_id );
		}
		if ( $dataset_id < 1 ) {
			return $allowed;
		}
		if ( ! get_post_meta( $dataset_id, Content_Type::$atp_legal_key, true ) ) {
			return $allowed;
		}
		if ( ! $user instanceof \PRC\Platform\User_Accounts\User_Data ) {
			return new WP_Error(
				'atp_required',
				'ATP acceptance is required to download this dataset.',
				array( 'status' => 403 )
			);
		}
		if ( true !== $user->check_atp() ) {
			return new WP_Error(
				'atp_required',
				'ATP acceptance is required to download this dataset.',
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * ATP dataset ID that uses this attachment, if any.
	 *
	 * Used when the generic grant omits dataset_id so ATP cannot be skipped
	 * by POSTing a dataset attachment ID to protected-files/download.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return int Dataset post ID, or 0.
	 */
	private function atp_dataset_id_for_attachment( int $attachment_id ): int {
		if ( $attachment_id < 1 ) {
			return 0;
		}

		$query = new \WP_Query(
			array(
				'post_type'              => Content_Type::$post_object_name,
				'post_status'            => 'any',
				'fields'                 => 'ids',
				'posts_per_page'         => 20,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- grant-time ATP lookup; bounded to 20 IDs.
				'meta_query'             => array(
					array(
						'key'   => Content_Type::$download_meta_key,
						'value' => $attachment_id,
					),
				),
			)
		);

		$ids = is_array( $query->posts ) ? $query->posts : array();
		foreach ( $ids as $dataset_id ) {
			$dataset_id = (int) $dataset_id;
			if ( get_post_meta( $dataset_id, Content_Type::$atp_legal_key, true ) ) {
				return $dataset_id;
			}
		}

		return 0;
	}
}
