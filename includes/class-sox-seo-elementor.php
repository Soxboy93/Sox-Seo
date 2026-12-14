<?php
/**
 * SEO panel inside the Elementor editor.
 *
 * Elementor's editor hides WordPress's own screen, and with it the Sox SEO
 * box. This adds an "SEO" section to Elementor's page settings with the
 * title, description and focus keyword, the score and the Claude buttons.
 * The fields save straight to the page's SEO data, independently of
 * Elementor's own Update button.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Elementor {

	public static function init() {
		add_action( 'elementor/documents/register_controls', array( __CLASS__, 'controls' ) );
		add_action( 'elementor/editor/after_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * @param object $document Elementor document.
	 */
	public static function controls( $document ) {
		if ( ! class_exists( '\Elementor\Controls_Manager' ) || ! method_exists( $document, 'get_main_id' ) ) {
			return;
		}
		$post_id = (int) $document->get_main_id();
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! in_array( $post->post_type, Sox_SEO_Meta::post_types(), true ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$document->start_controls_section(
			'sox_seo_section',
			array(
				'label' => __( 'SEO (Sox SEO)', 'sox-seo' ),
				'tab'   => \Elementor\Controls_Manager::TAB_SETTINGS,
			)
		);
		$document->add_control(
			'sox_seo_panel',
			array(
				'type' => \Elementor\Controls_Manager::RAW_HTML,
				'raw'  => self::panel( $post_id ),
			)
		);
		$document->end_controls_section();
	}

	/**
	 * The panel's markup. Values are filled in by the script when the panel
	 * opens, so they are current even after changes in this session.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function panel( $post_id ) {
		$has_key = '' !== Sox_SEO_Options::api_key();
		ob_start();
		?>
		<style>.sox-seo-el label{display:block;margin:0 0 12px;font-size:12px;line-height:1.4}.sox-seo-el input[type=text],.sox-seo-el textarea{display:block;width:100%;margin-top:4px;box-sizing:border-box}.sox-seo-el .sox-seo-el-check{display:flex;gap:6px;align-items:center}.sox-seo-el-count{float:right;opacity:.7}.sox-seo-el-actions{display:flex;gap:6px;flex-wrap:wrap;margin:4px 0 8px}.sox-seo-el-score{display:flex;gap:8px;align-items:center;margin:0 0 14px;font-size:12px}.sox-seo-el-badge{display:inline-block;min-width:34px;padding:3px 8px;border-radius:10px;font-weight:700;text-align:center;background:#e2e8f0;color:#0f172a}.sox-seo-el-badge.good{background:#dcfce7;color:#14532d}.sox-seo-el-badge.ok{background:#fef3c7;color:#78350f}.sox-seo-el-badge.bad{background:#fee2e2;color:#7f1d1d}.sox-seo-el-issues{margin:8px 0 0 16px;padding:0;list-style:disc;font-size:12px;line-height:1.5}.sox-seo-el-status{font-size:12px;min-height:1em;margin:0}</style>
		<div class="sox-seo-el" data-post="<?php echo esc_attr( (string) $post_id ); ?>">
			<p class="sox-seo-el-score"><span class="sox-seo-el-badge">–</span> <span class="sox-seo-el-score-text"><?php esc_html_e( 'Loading…', 'sox-seo' ); ?></span></p>
			<label><?php esc_html_e( 'Focus keyword', 'sox-seo' ); ?>
				<input type="text" class="sox-seo-el-field" data-field="focus_keyword" dir="auto" />
			</label>
			<label><?php esc_html_e( 'SEO title', 'sox-seo' ); ?> <span class="sox-seo-el-count" data-for="title"></span>
				<input type="text" class="sox-seo-el-field" data-field="title" dir="auto" />
			</label>
			<label><?php esc_html_e( 'Meta description', 'sox-seo' ); ?> <span class="sox-seo-el-count" data-for="description"></span>
				<textarea class="sox-seo-el-field" data-field="description" rows="4" dir="auto"></textarea>
			</label>
			<label class="sox-seo-el-check"><input type="checkbox" class="sox-seo-el-field" data-field="noindex" /> <?php esc_html_e( 'Hide from search engines (noindex)', 'sox-seo' ); ?></label>
			<p class="sox-seo-el-actions">
				<button type="button" class="elementor-button sox-seo-el-save"><?php esc_html_e( 'Save SEO', 'sox-seo' ); ?></button>
				<?php if ( $has_key ) : ?>
					<button type="button" class="elementor-button sox-seo-el-generate"><?php esc_html_e( 'Write with Claude', 'sox-seo' ); ?></button>
				<?php endif; ?>
			</p>
			<p class="sox-seo-el-status" role="status"></p>
			<ul class="sox-seo-el-issues"></ul>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	public static function assets() {
		wp_enqueue_script( 'sox-seo-elementor', SOX_SEO_URL . 'assets/elementor.js', array( 'wp-api-fetch' ), SOX_SEO_VERSION, true );
		wp_localize_script(
			'sox-seo-elementor',
			'soxSeoEl',
			array(
				'saved'      => __( 'Saved.', 'sox-seo' ),
				'saving'     => __( 'Saving…', 'sox-seo' ),
				'writing'    => __( 'Claude is writing…', 'sox-seo' ),
				'written'    => __( 'Written. Check the text, then press Save SEO.', 'sox-seo' ),
				'score'      => __( 'On-page score', 'sox-seo' ),
				'unsaved'    => __( 'Not saved yet', 'sox-seo' ),
				'chars'      => __( '%d characters', 'sox-seo' ),
				'error'      => __( 'Something went wrong:', 'sox-seo' ),
			)
		);
	}
}
