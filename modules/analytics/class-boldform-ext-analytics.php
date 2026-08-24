<?php
/**
 * Analytics feature module.
 *
 * Tracks form views and extends the Core Reports page with:
 *  - A "Total Views" stat card and per-form conversion rates.
 *  - A Views vs Submissions dual-series line chart.
 *
 * @package BoldFormExt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Form analytics — view tracking and conversion reporting.
 */
class BoldForm_Ext_Analytics implements BoldForm_Ext_Module_Interface {

	/**
	 * Extended plugin instance.
	 *
	 * @var BoldForm_Ext
	 */
	private $ext;

	/**
	 * Constructor.
	 *
	 * @param BoldForm_Ext $ext Extended plugin instance.
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
	}

	/**
	 * Whether the analytics module is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->ext->is_module_enabled( 'analytics' );
	}

	/**
	 * Registers all module hooks.
	 *
	 * @param BoldForm_Ext_Loader $loader Hook loader.
	 * @return void
	 */
	public function register_hooks( BoldForm_Ext_Loader $loader ) {
		if ( ! $this->is_enabled() ) {
			return;
		}

		// Track views via a lightweight AJAX action (no-priv = frontend visitors).
		$loader->add_action( 'wp_ajax_boldform_track_view', $this, 'ajax_track_view' );
		$loader->add_action( 'wp_ajax_nopriv_boldform_track_view', $this, 'ajax_track_view' );

		// Enqueue the view-tracker asset and emit its per-form marker on the frontend.
		$loader->add_filter( 'boldform_form_output', $this, 'inject_view_tracker', 20, 4 );

		// Extend the Core Reports page.
		$loader->add_action( 'boldform_reports_after_stats', $this, 'render_stat_cards', 10, 1 );
		$loader->add_action( 'boldform_reports_after_chart', $this, 'render_views_chart', 10, 1 );
	}

	// ── Frontend view tracking ─────────────────────────────────────────────────

	/**
	 * Enqueues the view-tracker asset and appends this form's tracking marker.
	 *
	 * Runs on `boldform_form_output` (once per form render in the shortcode).
	 *
	 * The form ID, nonce and endpoint travel as data attributes on a hidden
	 * marker element rather than as inline JavaScript. Two reasons: Envato's
	 * WordPress plugin requirements disallow inline JS, and a render-time
	 * wp_add_inline_script() on an already-printed handle is silently dropped
	 * under block (FSE) themes — the failure this module previously worked
	 * around by registering a source-less stub handle. A plain footer asset
	 * reading the DOM has neither problem.
	 *
	 * @param string               $html        Rendered form HTML.
	 * @param int                  $form_id     Form ID.
	 * @param object               $form_record DB row.
	 * @param array<string, mixed> $settings    Form settings.
	 * @return string
	 */
	public function inject_view_tracker( string $html, int $form_id, $form_record, array $settings ): string {
		$js_path = BOLDFORM_EXT_PATH . 'modules/analytics/assets/view-tracker.js';
		$js_ver  = file_exists( $js_path ) ? (string) filemtime( $js_path ) : BOLDFORM_EXT_VERSION;

		wp_enqueue_script(
			'boldform-view-tracker',
			BOLDFORM_EXT_URL . 'modules/analytics/assets/view-tracker.js',
			array(),
			$js_ver,
			true
		);

		return $html . '<div class="boldform-view-tracker"'
			. ' data-boldform-view-track="' . absint( $form_id ) . '"'
			. ' data-view-nonce="' . esc_attr( wp_create_nonce( 'boldform_track_view_' . $form_id ) ) . '"'
			. ' data-view-endpoint="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"'
			. ' hidden></div>';
	}

	/**
	 * AJAX handler — increments the daily view count for a form.
	 *
	 * @return void
	 */
	public function ajax_track_view(): void {
		$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$nonce   = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $form_id || ! wp_verify_nonce( $nonce, 'boldform_track_view_' . $form_id ) ) {
			wp_send_json_error( null, 403 );
		}

		// Throttle: count at most one view per visitor per form per ~6 hours, so a
		// page refresh loop can't amplify writes (or inflate the metric). Cookie-based
		// — no server state, and it naturally de-dups repeat views.
		$cookie = 'boldform_viewed_' . $form_id;
		if ( ! empty( $_COOKIE[ $cookie ] ) ) {
			wp_send_json_success();
		}

		global $wpdb;

		$table     = $wpdb->prefix . 'boldform_form_views';
		$today     = wp_date( 'Y-m-d' );

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"INSERT INTO `{$table}` (form_id, view_date, view_count) VALUES (%d, %s, 1) -- phpcs:ignore
				ON DUPLICATE KEY UPDATE view_count = view_count + 1",
				$form_id,
				$today
			)
		);

		if ( ! headers_sent() ) {
			setcookie( $cookie, '1', time() + ( 6 * HOUR_IN_SECONDS ), COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN );
		}

		wp_send_json_success();
	}

	// ── Reports page extensions ────────────────────────────────────────────────

	/**
	 * Injects a "Total Views" stat card and overall conversion rate card
	 * after the Core stat cards row.
	 *
	 * Hooked to `boldform_reports_after_stats`.
	 *
	 * @param array<string, mixed> $stats Stats passed by the Core reports page.
	 * @return void
	 */
	public function render_stat_cards( array $stats ): void {
		global $wpdb;

		$views_table = $wpdb->prefix . 'boldform_form_views';

		// Cache the full-table aggregate briefly so repeated Reports loads don't
		// re-scan the views table each time.
		$total_views = get_transient( 'boldform_ext_total_views' );
		if ( false === $total_views ) {
			$total_views = (int) $wpdb->get_var( "SELECT SUM(view_count) FROM `{$views_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			set_transient( 'boldform_ext_total_views', $total_views, 5 * MINUTE_IN_SECONDS );
		}
		$total_views = (int) $total_views;

		$total_entries = (int) ( $stats['total_entries'] ?? 0 );
		$conv_rate     = $total_views > 0
			? round( ( $total_entries / $total_views ) * 100, 1 )
			: 0.0;

		?>
		<div class="boldform-reports-stats boldform-reports-stats--ext">
			<div class="boldform-stat-card">
				<div class="boldform-stat-card__icon boldform-stat-card__icon--views">
					<span class="dashicons dashicons-visibility"></span>
				</div>
				<div class="boldform-stat-card__body">
					<span class="boldform-stat-card__value"><?php echo number_format( $total_views ); ?></span>
					<span class="boldform-stat-card__label"><?php esc_html_e( 'Total Views', 'boldform' ); ?></span>
				</div>
			</div>
			<div class="boldform-stat-card">
				<div class="boldform-stat-card__icon boldform-stat-card__icon--conversion">
					<span class="dashicons dashicons-chart-line"></span>
				</div>
				<div class="boldform-stat-card__body">
					<span class="boldform-stat-card__value"><?php echo esc_html( $conv_rate ); ?>%</span>
					<span class="boldform-stat-card__label"><?php esc_html_e( 'Conversion Rate', 'boldform' ); ?></span>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Injects a "Views vs Submissions" dual-series line chart after the Core chart row.
	 *
	 * Hooked to `boldform_reports_after_chart`.
	 *
	 * @param array<string, mixed> $chart_data Labels and submission values from Core.
	 * @return void
	 */
	public function render_views_chart( array $chart_data ): void {
		global $wpdb;

		$views_table = $wpdb->prefix . 'boldform_form_views';
		$chart_labels = (array) ( $chart_data['chart_labels'] ?? array() );
		$submissions  = array_map( 'intval', (array) ( $chart_data['chart_values'] ?? array() ) );

		// Build 30-day views array aligned to the same labels (cached briefly).
		$daily_views_data = get_transient( 'boldform_ext_daily_views_30' );
		if ( false === $daily_views_data ) {
			$daily_views_data = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT view_date, SUM(view_count) AS total FROM `{$views_table}` WHERE view_date >= %s GROUP BY view_date ORDER BY view_date ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					wp_date( 'Y-m-d', strtotime( '-30 days' ) )
				)
			);

			if ( ! is_array( $daily_views_data ) ) {
				$daily_views_data = array();
			}

			set_transient( 'boldform_ext_daily_views_30', $daily_views_data, 5 * MINUTE_IN_SECONDS );
		}

		$views_map = array();
		foreach ( $daily_views_data as $row ) {
			$views_map[ $row->view_date ] = (int) $row->total;
		}

		$views_values = array();
		for ( $i = 29; $i >= 0; $i-- ) {
			$date           = wp_date( 'Y-m-d', strtotime( "-{$i} days" ) );
			$views_values[] = isset( $views_map[ $date ] ) ? $views_map[ $date ] : 0;
		}

		?>
		<div class="boldform-reports-row boldform-reports-row--ext">
			<div class="boldform-reports-chart-card">
				<div class="boldform-reports-card-header">
					<h2><span class="dashicons dashicons-chart-line"></span> <?php esc_html_e( 'Views vs Submissions', 'boldform' ); ?></h2>
					<span class="boldform-reports-card-header__sub">
						<?php esc_html_e( 'Last 30 Days', 'boldform' ); ?>
						<span class="boldform-ext-badge"><?php esc_html_e( 'Analytics', 'boldform' ); ?></span>
					</span>
				</div>
				<canvas id="boldform-views-chart" height="300"></canvas>
				<div class="boldform-chart-legend">
					<span class="boldform-chart-legend__item boldform-chart-legend__item--views">
						<span class="boldform-chart-legend__dot"></span>
						<?php esc_html_e( 'Views', 'boldform' ); ?>
					</span>
					<span class="boldform-chart-legend__item boldform-chart-legend__item--submissions">
						<span class="boldform-chart-legend__dot"></span>
						<?php esc_html_e( 'Submissions', 'boldform' ); ?>
					</span>
				</div>
			</div>
		</div>

		<?php
		wp_localize_script(
			'boldform-admin',
			'boldformExtAnalytics',
			array(
				'chartLabels'      => $chart_labels,
				'chartViews'       => $views_values,
				'chartSubmissions' => $submissions,
				'labelViews'       => __( 'Views', 'boldform' ),
				'labelSubmissions' => __( 'Submissions', 'boldform' ),
			)
		);
		wp_add_inline_script(
			'boldform-admin',
			'(function(){
				var labels=boldformExtAnalytics.chartLabels;
				var views=boldformExtAnalytics.chartViews;
				var submissions=boldformExtAnalytics.chartSubmissions;
				var canvas=document.getElementById("boldform-views-chart");
				if(!canvas)return;
				var ctx=canvas.getContext("2d");
				var dpr=window.devicePixelRatio||1;
				var rect=canvas.parentElement.getBoundingClientRect();
				var w=rect.width,h=300;
				canvas.width=w*dpr;canvas.height=h*dpr;
				canvas.style.width=w+"px";canvas.style.height=h+"px";
				ctx.scale(dpr,dpr);
				var padL=50,padR=20,padT=20,padB=50;
				var chartW=w-padL-padR,chartH=h-padT-padB;
				var allVals=views.concat(submissions);
				var maxVal=Math.max.apply(null,allVals)||1;
				var step=Math.ceil(maxVal/5)||1;
				maxVal=step*5;
				ctx.strokeStyle="#e2e8f0";ctx.lineWidth=1;ctx.fillStyle="#94a3b8";
				ctx.font="11px -apple-system,BlinkMacSystemFont,\"Segoe UI\",Roboto,sans-serif";
				ctx.textAlign="right";ctx.textBaseline="middle";
				for(var i=0;i<=5;i++){
					var gy=Math.round(padT+chartH-(chartH*i/5))+0.5;
					ctx.beginPath();ctx.setLineDash(i===0?[]:[4,4]);
					ctx.moveTo(padL,gy);ctx.lineTo(w-padR,gy);ctx.stroke();
					ctx.fillText(String(step*i),padL-10,gy);
				}
				ctx.setLineDash([]);
				function drawLine(data,color){
					if(!data.length)return;
					var slotW=chartW/data.length;
					ctx.beginPath();ctx.strokeStyle=color;ctx.lineWidth=2;ctx.lineJoin="round";
					for(var di=0;di<data.length;di++){
						var px=padL+slotW*di+slotW/2;
						var py=padT+chartH-(maxVal>0?(data[di]/maxVal)*chartH:0);
						if(di===0){ctx.moveTo(px,py);}else{ctx.lineTo(px,py);}
					}
					ctx.stroke();
					var gradient=ctx.createLinearGradient(0,padT,0,padT+chartH);
					gradient.addColorStop(0,color.replace("))",",0.15)").replace("rgb","rgba"));
					gradient.addColorStop(1,color.replace("))",",0)").replace("rgb","rgba"));
					ctx.beginPath();
					for(var fi=0;fi<data.length;fi++){
						var fpx=padL+slotW*fi+slotW/2;
						var fpy=padT+chartH-(maxVal>0?(data[fi]/maxVal)*chartH:0);
						if(fi===0){ctx.moveTo(fpx,fpy);}else{ctx.lineTo(fpx,fpy);}
					}
					var lastX=padL+slotW*(data.length-1)+slotW/2;
					ctx.lineTo(lastX,padT+chartH);ctx.lineTo(padL+slotW/2,padT+chartH);
					ctx.closePath();ctx.fillStyle=gradient;ctx.fill();
					ctx.fillStyle=color;
					for(var pi=0;pi<data.length;pi++){
						var dpx=padL+slotW*pi+slotW/2;
						var dpy=padT+chartH-(maxVal>0?(data[pi]/maxVal)*chartH:0);
						ctx.beginPath();ctx.arc(dpx,dpy,3,0,Math.PI*2);ctx.fill();
					}
				}
				drawLine(views,"rgb(16,185,129)");
				drawLine(submissions,"rgb(59,130,246)");
				ctx.fillStyle="#94a3b8";
				ctx.font="10px -apple-system,BlinkMacSystemFont,\"Segoe UI\",Roboto,sans-serif";
				ctx.textAlign="center";ctx.textBaseline="top";
				var slotW2=chartW/labels.length;
				var labelStep=labels.length<=15?1:Math.ceil(labels.length/10);
				for(var k=0;k<labels.length;k++){
					if(k%labelStep===0){
						var lx=padL+slotW2*k+slotW2/2;
						ctx.save();ctx.translate(lx,padT+chartH+10);ctx.rotate(-0.45);
						ctx.fillText(labels[k],0,0);ctx.restore();
					}
				}
				var tip=document.createElement("div");
				tip.className="boldform-chart-tooltip";
				canvas.parentElement.style.position="relative";
				canvas.parentElement.appendChild(tip);
				canvas.addEventListener("mousemove",function(e){
					var cr=canvas.getBoundingClientRect();
					var mx=e.clientX-cr.left;
					var sw=chartW/labels.length;
					var idx=Math.floor((mx-padL)/sw);
					if(idx>=0&&idx<labels.length){
						tip.innerHTML="<strong>"+labels[idx]+"</strong><br>"+
							"<span style=\"color:rgb(16,185,129)\">"+boldformExtAnalytics.labelViews+": "+views[idx]+"</span><br>"+
							"<span style=\"color:rgb(59,130,246)\">"+boldformExtAnalytics.labelSubmissions+": "+submissions[idx]+"</span>";
						tip.style.display="block";tip.style.left=(padL+sw*idx+sw/2)+"px";tip.style.top="10px";
					}else{tip.style.display="none";}
				});
				canvas.addEventListener("mouseleave",function(){tip.style.display="none";});
			})();'
		);
		?>
		<?php
	}
}
