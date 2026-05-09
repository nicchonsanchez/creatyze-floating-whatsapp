<?php
/**
 * Plugin Name:       Creatyze — Botão flutuante de WhatsApp
 * Plugin URI:        https://creatyze.com
 * Description:       Botão fixo no canto inferior direito que abre o WhatsApp. Lê o número da JetEngine Options Page (campo selecionável). Aceita número em qualquer formato e normaliza pra wa.me. Configurável via Configurações → Botão WhatsApp.
 * Version:           1.9.3
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Creatyze Studios
 * Author URI:        https://creatyze.com
 * License:           GPL-2.0+
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       creatyze-fwa
 *
 * @package CreatyzeFWA
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =============================================================
 *  CONSTANTES
 * ============================================================= */

define( 'CREATYZE_FWA_VERSION', '1.9.3' );
define( 'CREATYZE_FWA_OPTION_KEY', 'creatyze_fwa_settings' );
define( 'CREATYZE_FWA_SLUG', 'creatyze-fwa' );
define( 'CREATYZE_FWA_FILE', __FILE__ );
define( 'CREATYZE_FWA_URL', plugin_dir_url( __FILE__ ) );

/**
 * Detecta se estamos na settings page do plugin. Útil pra hooks
 * condicionais (suprimir notices, carregar CSS, etc).
 */
function creatyze_fwa_is_settings_page() {
	if ( ! is_admin() || ! function_exists( 'get_current_screen' ) ) {
		return false;
	}
	$screen = get_current_screen();
	return $screen && 'settings_page_' . CREATYZE_FWA_SLUG === $screen->id;
}

/* =============================================================
 *  DEFAULTS
 * ============================================================= */

function creatyze_fwa_defaults() {
	return array(
		'tooltip_text'  => __( 'Fale comigo no WhatsApp', 'creatyze-fwa' ),
		'prefill_text'  => '',
		// link_source: 'auto' (info-de-contato → whatsapp_link), 'jetengine:<slug>:<field>' ou 'custom'.
		'link_source'   => 'auto',
		'override_link' => '',
		'bg_color'      => '#25d366',
		'enable_pulse'  => '1',
		'hide_mobile'   => '0',
		'hide_desktop'  => '0',
		'hidden_pages'  => array(),
	);
}

function creatyze_fwa_get_settings() {
	$saved = get_option( CREATYZE_FWA_OPTION_KEY, array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, creatyze_fwa_defaults() );
}

/* =============================================================
 *  JETENGINE — DESCOBERTA E LEITURA DE CAMPOS
 *  Discover percorre wp_options procurando pages do JetEngine
 *  e devolve uma lista plana de [slug, field, value]. Read lê
 *  um campo específico tentando 3 caminhos (API, options keys
 *  com prefixo "_pages_", e sem prefixo).
 * ============================================================= */

/**
 * Lista de prefixos conhecidos que JetEngine usa pra guardar
 * pages de options no wp_options. Versões diferentes do plugin
 * usam variações com underline e/ou hífen.
 */
function creatyze_fwa_jet_option_prefixes() {
	return array(
		'jet_engine_options_pages_',
		'jet_engine_options_',
		'jet-engine-options-pages-',
		'jet-engine-options-',
		'jet_options_pages_',
	);
}

/**
 * Discover percorre wp_options procurando qualquer entrada que
 * pareça ser uma options page do JetEngine, em qualquer formato
 * conhecido. Retorna lista plana de [slug, field, value].
 */
function creatyze_fwa_discover_jet_fields() {
	global $wpdb;

	$conditions = array();
	foreach ( creatyze_fwa_jet_option_prefixes() as $prefix ) {
		$conditions[] = $wpdb->prepare( 'option_name LIKE %s', $wpdb->esc_like( $prefix ) . '%' );
	}
	$where = '(' . implode( ' OR ', $conditions ) . ')';
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$rows = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE $where" );

	$fields = array();
	$seen   = array();

	foreach ( $rows as $row ) {
		// Tira o prefixo (qualquer um dos conhecidos) → sobra o slug.
		$slug = $row->option_name;
		foreach ( creatyze_fwa_jet_option_prefixes() as $prefix ) {
			if ( 0 === strpos( $slug, $prefix ) ) {
				$slug = substr( $slug, strlen( $prefix ) );
				break;
			}
		}
		if ( empty( $slug ) ) {
			continue;
		}
		// Dedupe por slug — se a mesma page aparece em 2 formatos, pega o primeiro.
		if ( isset( $seen[ $slug ] ) ) {
			continue;
		}
		$seen[ $slug ] = true;

		$values = maybe_unserialize( $row->option_value );
		if ( ! is_array( $values ) ) {
			continue;
		}

		foreach ( $values as $field_name => $field_value ) {
			if ( ! is_string( $field_value ) && ! is_numeric( $field_value ) ) {
				continue;
			}
			$fields[] = array(
				'slug'        => $slug,
				'field'       => $field_name,
				'value'       => (string) $field_value,
				'option_name' => $row->option_name,
			);
		}
	}

	return $fields;
}

/**
 * Lê um campo de uma options page do JetEngine. Tenta múltiplos
 * caminhos antes de desistir, pra cobrir variações de versão e
 * convenções de armazenamento.
 */
function creatyze_fwa_read_jet_field( $slug, $field ) {
	// 1) API pública (free function) — algumas versões.
	if ( function_exists( 'jet_engine_options_page' ) ) {
		$maybe = jet_engine_options_page( $slug, $field );
		if ( is_string( $maybe ) && '' !== $maybe ) {
			return $maybe;
		}
	}

	// 2) API via singleton (versões 2.x+).
	if ( function_exists( 'jet_engine' ) ) {
		$je = jet_engine();
		if ( ! empty( $je->options_pages ) && method_exists( $je->options_pages, 'get_options' ) ) {
			$maybe = $je->options_pages->get_options( $slug, $field );
			if ( is_string( $maybe ) && '' !== $maybe ) {
				return $maybe;
			}
		}
	}

	// 3) Leitura direta em options keys conhecidas (todos os prefixos).
	foreach ( creatyze_fwa_jet_option_prefixes() as $prefix ) {
		$stored = get_option( $prefix . $slug );
		if ( is_array( $stored ) && isset( $stored[ $field ] ) && '' !== $stored[ $field ] ) {
			return (string) $stored[ $field ];
		}
	}

	// 4) Última cartada — varre TODAS as options que contêm o slug.
	global $wpdb;
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
			'%' . $wpdb->esc_like( $slug ) . '%'
		)
	);
	foreach ( $rows as $row ) {
		$values = maybe_unserialize( $row->option_value );
		if ( is_array( $values ) && isset( $values[ $field ] ) && '' !== $values[ $field ] ) {
			return (string) $values[ $field ];
		}
	}

	return '';
}

/* =============================================================
 *  NORMALIZADOR
 *  Aceita qualquer formato razoável de input (número solto,
 *  com máscara, com DDI, ou URL wa.me/api.whatsapp.com já
 *  pronta) e devolve sempre uma URL "https://wa.me/<digits>".
 *
 *  Exemplos:
 *    "62 99905-5318"                     → https://wa.me/5562999055318
 *    "(62) 99905-5318"                   → https://wa.me/5562999055318
 *    "5562999055318"                     → https://wa.me/5562999055318
 *    "https://wa.me/5562999055318"       → https://wa.me/5562999055318 (passa direto)
 *    "https://api.whatsapp.com/send?..." → preserva
 *    ""                                  → ""
 * ============================================================= */

function creatyze_fwa_normalize_link( $input ) {
	$input = trim( (string) $input );
	if ( '' === $input ) {
		return '';
	}

	// Já é URL de WhatsApp → preserva intacta (pode ter ?text=, etc).
	if ( preg_match( '#^https?://(wa\.me|api\.whatsapp\.com|whatsapp\.com|chat\.whatsapp\.com)/#i', $input ) ) {
		return esc_url_raw( $input );
	}

	// Caso contrário, mantém só os dígitos.
	$digits = preg_replace( '/\D/', '', $input );
	if ( '' === $digits ) {
		return '';
	}

	// Heurística DDI:
	//  - 8 a 11 dígitos  → assume número brasileiro sem DDI, prefixa 55.
	//  - 12+ dígitos     → assume DDI já incluso, mantém.
	//  - menos de 8      → input incompleto, devolve vazio (evita link quebrado).
	$len = strlen( $digits );
	if ( $len < 8 ) {
		return '';
	}
	if ( $len <= 11 ) {
		$digits = '55' . $digits;
	}

	return 'https://wa.me/' . $digits;
}

/* =============================================================
 *  RESOLVER DO LINK
 *  Decide de onde vem o link com base em link_source e normaliza.
 * ============================================================= */

function creatyze_fwa_get_whatsapp_link() {
	$settings = creatyze_fwa_get_settings();
	$source   = $settings['link_source'];

	$raw = '';

	if ( 'custom' === $source ) {
		$raw = $settings['override_link'];
	} elseif ( 0 === strpos( $source, 'jetengine:' ) ) {
		$rest  = substr( $source, strlen( 'jetengine:' ) );
		$parts = explode( ':', $rest, 2 );
		if ( 2 === count( $parts ) ) {
			$raw = creatyze_fwa_read_jet_field( $parts[0], $parts[1] );
		}
	} else {
		// 'auto' — comportamento padrão histórico.
		$raw = creatyze_fwa_read_jet_field( 'info-de-contato', 'whatsapp_link' );
	}

	$link = creatyze_fwa_normalize_link( $raw );

	/**
	 * Filtro pra outros devs sobrescreverem o link final.
	 *
	 * @param string $link
	 * @param array  $settings
	 */
	return apply_filters( 'creatyze_fwa_link', $link, $settings );
}

/* =============================================================
 *  RENDERER
 * ============================================================= */

function creatyze_fwa_should_render() {
	$settings = creatyze_fwa_get_settings();

	if ( ! empty( $settings['hidden_pages'] ) && is_array( $settings['hidden_pages'] ) ) {
		$current_id = get_queried_object_id();
		if ( $current_id && in_array( (string) $current_id, array_map( 'strval', $settings['hidden_pages'] ), true ) ) {
			return false;
		}
	}

	/**
	 * @param bool $render Default true.
	 */
	return apply_filters( 'creatyze_fwa_should_render', true );
}

/**
 * Encoder compatível com JavaScript encodeURIComponent.
 *
 * PHP rawurlencode é mais agressivo que o JS encodeURIComponent —
 * encoda chars que JS deixa passar (! * ' ( ) ~). WhatsApp parser
 * processa esses dois inputs de forma diferente em algumas versões,
 * então mimicar o JS aumenta compatibilidade com clients que esperam
 * exatamente o que o navegador produziria via JS.
 */
function creatyze_fwa_js_encode( $str ) {
	return strtr(
		rawurlencode( (string) $str ),
		array(
			'%21' => '!',
			'%2A' => '*',
			'%27' => "'",
			'%28' => '(',
			'%29' => ')',
			'%7E' => '~',
		)
	);
}

/**
 * Extrai os dígitos do número de qualquer URL de WhatsApp.
 * Aceita wa.me/55... ou api.whatsapp.com/send?phone=55...
 */
function creatyze_fwa_extract_phone( $link ) {
	if ( preg_match( '#wa\.me/(\d+)#', $link, $m ) ) {
		return $m[1];
	}
	if ( preg_match( '#[?&]phone=(\d+)#', $link, $m ) ) {
		return $m[1];
	}
	return '';
}

function creatyze_fwa_build_href( $link, $prefill ) {
	// Normaliza tudo pra api.whatsapp.com/send?phone=X — comporta um
	// pouco diferente que wa.me em algumas versões (incluindo respeito
	// melhor a quebras de linha).
	$phone = creatyze_fwa_extract_phone( $link );
	if ( '' !== $phone ) {
		$base = 'https://api.whatsapp.com/send?phone=' . $phone;
	} else {
		$base = $link;
	}

	if ( '' === $prefill ) {
		return $base;
	}
	$separator = ( false === strpos( $base, '?' ) ) ? '?' : '&';

	// 1) Normaliza line endings: \r\n (Windows) e \r (Mac antigo) → \n.
	$prefill = preg_replace( "/\r\n|\r/", "\n", $prefill );

	// 2) Workaround pra bug do WhatsApp Web/app: em algumas versões,
	//    %0A é stripado E os caracteres ao redor são colados sem espaço
	//    ("Olá!\nEncontrei" vira "Olá!Encontrei"). Adicionando um espaço
	//    antes do \n, garantimos que se o WA renderizar a quebra, fica
	//    bonito (espaço-final invisível); se ignorar, pelo menos as
	//    palavras ficam separadas por espaço.
	$prefill = preg_replace( "/(\S)\n/", "$1 \n", $prefill );

	// 3) Encode JS-compatible (não encoda ! * ' ( ) ~) — o WhatsApp
	//    espera o que o navegador produz com encodeURIComponent.
	return $base . $separator . 'text=' . creatyze_fwa_js_encode( $prefill );
}

/**
 * Converte "#RRGGBB" ou "#RGB" em "R, G, B" pra usar dentro de rgba().
 */
function creatyze_fwa_hex_to_rgb_components( $hex ) {
	$hex = ltrim( (string) $hex, '#' );
	if ( 3 === strlen( $hex ) ) {
		$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
	}
	if ( 6 !== strlen( $hex ) ) {
		return '37, 211, 102'; // fallback verde WhatsApp
	}
	return hexdec( substr( $hex, 0, 2 ) ) . ', ' . hexdec( substr( $hex, 2, 2 ) ) . ', ' . hexdec( substr( $hex, 4, 2 ) );
}

function creatyze_fwa_render() {
	if ( ! creatyze_fwa_should_render() ) {
		return;
	}

	$link = creatyze_fwa_get_whatsapp_link();
	if ( empty( $link ) ) {
		return;
	}

	$settings = creatyze_fwa_get_settings();
	$href     = creatyze_fwa_build_href( $link, $settings['prefill_text'] );
	$tooltip  = $settings['tooltip_text'];
	$bg       = $settings['bg_color'] ? $settings['bg_color'] : '#25d366';
	$bg_rgb   = creatyze_fwa_hex_to_rgb_components( $bg );

	$classes = array( 'cz-float-wa' );
	if ( '1' === $settings['enable_pulse'] ) {
		$classes[] = 'cz-float-wa--pulse';
	}
	if ( '1' === $settings['hide_mobile'] ) {
		$classes[] = 'cz-float-wa--hide-mobile';
	}
	if ( '1' === $settings['hide_desktop'] ) {
		$classes[] = 'cz-float-wa--hide-desktop';
	}

	?>
	<a
		class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"
		href="<?php echo esc_url( $href ); ?>"
		target="_blank"
		rel="noopener noreferrer"
		aria-label="<?php echo esc_attr( $tooltip ); ?>"
		data-cz-tooltip="<?php echo esc_attr( $tooltip ); ?>"
	>
		<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
			<path d="M.057 24l1.687-6.163a11.867 11.867 0 0 1-1.587-5.946C.16 5.335 5.495 0 12.05 0a11.817 11.817 0 0 1 8.413 3.488 11.824 11.824 0 0 1 3.48 8.414c-.003 6.557-5.338 11.892-11.893 11.892a11.9 11.9 0 0 1-5.688-1.448L.057 24zm6.597-3.807c1.676.995 3.276 1.591 5.392 1.592 5.448 0 9.886-4.434 9.889-9.885.002-5.462-4.415-9.89-9.881-9.892-5.452 0-9.887 4.434-9.889 9.884a9.86 9.86 0 0 0 1.51 5.26l-.999 3.648 3.978-.607zm11.387-5.464c-.074-.124-.272-.198-.57-.347-.297-.149-1.758-.868-2.031-.967-.272-.099-.47-.149-.669.149-.198.297-.768.967-.941 1.165-.173.198-.347.223-.644.074-.297-.149-1.255-.462-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.297-.347.446-.521.151-.172.2-.296.3-.495.099-.198.05-.372-.025-.521-.075-.148-.669-1.611-.916-2.206-.242-.579-.487-.501-.669-.51l-.57-.01c-.198 0-.52.074-.792.372s-1.04 1.016-1.04 2.479 1.065 2.876 1.213 3.074c.149.198 2.095 3.2 5.076 4.487.709.306 1.263.489 1.694.626.712.226 1.36.194 1.872.118.571-.085 1.758-.719 2.006-1.413.248-.695.248-1.29.173-1.414z" />
		</svg>
	</a>
	<style>
		.cz-float-wa {
			--cz-fwa-bg: <?php echo esc_attr( $bg ); ?>;
			position: fixed;
			right: 24px;
			bottom: 24px;
			z-index: 9999;
			display: inline-flex;
			align-items: center;
			justify-content: center;
			width: 60px;
			height: 60px;
			color: #fff;
			background-color: var(--cz-fwa-bg);
			border-radius: 50%;
			box-shadow: 0 12px 32px rgba(0, 0, 0, 0.18);
			transition: transform 200ms ease-out, box-shadow 200ms ease-out;
		}
		.cz-float-wa svg { width: 32px; height: 32px; }
		.cz-float-wa:hover,
		.cz-float-wa:focus-visible {
			transform: scale(1.08);
			box-shadow: 0 16px 40px rgba(0, 0, 0, 0.28);
			color: #fff;
		}
		.cz-float-wa:focus-visible {
			outline: 2px solid var(--cz-fwa-bg);
			outline-offset: 4px;
		}

		.cz-float-wa::before {
			content: attr(data-cz-tooltip);
			position: absolute;
			right: calc(100% + 12px);
			top: 50%;
			transform: translateY(-50%) translateX(8px);
			padding: 8px 14px;
			background: #111;
			color: #fff;
			font-size: 13px;
			font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
			line-height: 1.2;
			white-space: nowrap;
			border-radius: 8px;
			opacity: 0;
			pointer-events: none;
			transition: opacity 180ms ease-out, transform 180ms ease-out;
		}
		.cz-float-wa::after {
			content: "";
			position: absolute;
			right: calc(100% + 4px);
			top: 50%;
			transform: translateY(-50%) translateX(8px);
			border: 6px solid transparent;
			border-left-color: #111;
			opacity: 0;
			pointer-events: none;
			transition: opacity 180ms ease-out, transform 180ms ease-out;
		}
		.cz-float-wa:hover::before,
		.cz-float-wa:focus-visible::before,
		.cz-float-wa:hover::after,
		.cz-float-wa:focus-visible::after {
			opacity: 1;
			transform: translateY(-50%) translateX(0);
		}

		/* Ripple effect — halo expandindo na cor do botão. Bem mais
		   visível que o pulse anterior (que só animava box-shadow sutil). */
		.cz-float-wa--pulse {
			animation: cz-float-wa-pulse 2s ease-out infinite;
		}
		@keyframes cz-float-wa-pulse {
			0% {
				box-shadow: 0 12px 32px rgba(0, 0, 0, 0.18),
				            0 0 0 0 rgba(<?php echo esc_attr( $bg_rgb ); ?>, 0.55);
			}
			70% {
				box-shadow: 0 12px 32px rgba(0, 0, 0, 0.18),
				            0 0 0 18px rgba(<?php echo esc_attr( $bg_rgb ); ?>, 0);
			}
			100% {
				box-shadow: 0 12px 32px rgba(0, 0, 0, 0.18),
				            0 0 0 0 rgba(<?php echo esc_attr( $bg_rgb ); ?>, 0);
			}
		}

		@media (max-width: 768px) {
			.cz-float-wa--hide-mobile { display: none !important; }
			.cz-float-wa { width: 52px; height: 52px; right: 16px; bottom: 16px; }
			.cz-float-wa svg { width: 28px; height: 28px; }
			.cz-float-wa::before, .cz-float-wa::after { display: none; }
		}
		@media (min-width: 769px) {
			.cz-float-wa--hide-desktop { display: none !important; }
		}

		@media (prefers-reduced-motion: reduce) {
			.cz-float-wa--pulse { animation: none; }
			.cz-float-wa:hover { transform: none; }
		}
	</style>
	<?php
}
add_action( 'wp_footer', 'creatyze_fwa_render' );

/* =============================================================
 *  ADMIN — SETTINGS PAGE
 * ============================================================= */

function creatyze_fwa_register_settings() {
	register_setting(
		'creatyze_fwa_settings_group',
		CREATYZE_FWA_OPTION_KEY,
		array(
			'type'              => 'array',
			'sanitize_callback' => 'creatyze_fwa_sanitize_settings',
			'default'           => creatyze_fwa_defaults(),
		)
	);
}
add_action( 'admin_init', 'creatyze_fwa_register_settings' );

function creatyze_fwa_sanitize_settings( $input ) {
	$defaults = creatyze_fwa_defaults();
	if ( ! is_array( $input ) ) {
		return $defaults;
	}

	$out                  = array();
	$out['tooltip_text']  = sanitize_text_field( $input['tooltip_text'] ?? $defaults['tooltip_text'] );
	// Sanitiza e normaliza line endings (\r\n Windows → \n Unix).
	$prefill_raw         = sanitize_textarea_field( $input['prefill_text'] ?? '' );
	$out['prefill_text'] = preg_replace( "/\r\n|\r/", "\n", $prefill_raw );
	// override_link aceita formato livre — normalize só roda na renderização.
	$out['override_link'] = sanitize_text_field( $input['override_link'] ?? '' );
	$out['bg_color']      = preg_match( '/^#[0-9a-fA-F]{3,8}$/', $input['bg_color'] ?? '' )
		? $input['bg_color']
		: $defaults['bg_color'];
	$out['enable_pulse']  = empty( $input['enable_pulse'] ) ? '0' : '1';
	$out['hide_mobile']   = empty( $input['hide_mobile'] ) ? '0' : '1';
	$out['hide_desktop']  = empty( $input['hide_desktop'] ) ? '0' : '1';

	// link_source aceita: 'auto', 'custom', ou 'jetengine:<slug>:<field>'.
	$source = sanitize_text_field( $input['link_source'] ?? 'auto' );
	if ( 'auto' === $source || 'custom' === $source ) {
		$out['link_source'] = $source;
	} elseif ( preg_match( '/^jetengine:[a-z0-9_-]+:[a-z0-9_-]+$/i', $source ) ) {
		$out['link_source'] = $source;
	} else {
		$out['link_source'] = 'auto';
	}

	$out['hidden_pages'] = array();
	if ( ! empty( $input['hidden_pages'] ) && is_array( $input['hidden_pages'] ) ) {
		foreach ( $input['hidden_pages'] as $id ) {
			$id = absint( $id );
			if ( $id > 0 ) {
				$out['hidden_pages'][] = (string) $id;
			}
		}
	}
	return $out;
}

function creatyze_fwa_register_menu() {
	add_options_page(
		__( 'Botão WhatsApp', 'creatyze-fwa' ),
		__( 'Botão WhatsApp', 'creatyze-fwa' ),
		'manage_options',
		CREATYZE_FWA_SLUG,
		'creatyze_fwa_render_settings_page'
	);
}
add_action( 'admin_menu', 'creatyze_fwa_register_menu' );

function creatyze_fwa_enqueue_admin_assets( $hook ) {
	if ( 'settings_page_' . CREATYZE_FWA_SLUG !== $hook ) {
		return;
	}
	wp_enqueue_style( 'wp-color-picker' );
	wp_enqueue_script( 'wp-color-picker' );

	$inline = "
		jQuery(function(\$){
			\$('.cz-fwa-color-picker').wpColorPicker();
			function toggleCustomRow(){
				var src = \$('#cz_fwa_source').val();
				\$('#cz_fwa_custom_row').toggle(src === 'custom');
			}
			\$('#cz_fwa_source').on('change', toggleCustomRow);
			toggleCustomRow();
		});
	";
	wp_add_inline_script( 'wp-color-picker', $inline );
}
add_action( 'admin_enqueue_scripts', 'creatyze_fwa_enqueue_admin_assets' );

/**
 * Limpa a settings page de poluição de outros plugins (cache do
 * WP Rocket, firewall do Wordfence, banners de upgrade, etc).
 * Roda só no escopo desta página — outros painéis ficam intactos.
 */
function creatyze_fwa_suppress_other_notices() {
	if ( ! creatyze_fwa_is_settings_page() ) {
		return;
	}
	remove_all_actions( 'admin_notices' );
	remove_all_actions( 'all_admin_notices' );
	remove_all_actions( 'user_admin_notices' );
	remove_all_actions( 'network_admin_notices' );
}
add_action( 'in_admin_header', 'creatyze_fwa_suppress_other_notices', 1000 );

function creatyze_fwa_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$settings   = creatyze_fwa_get_settings();
	$pages      = get_pages( array( 'sort_column' => 'post_title', 'sort_order' => 'asc' ) );
	$resolved   = creatyze_fwa_get_whatsapp_link();
	$href_full  = $resolved ? creatyze_fwa_build_href( $resolved, $settings['prefill_text'] ) : '';
	$jet_fields = creatyze_fwa_discover_jet_fields();
	$logo_url   = CREATYZE_FWA_URL . 'assets/creatyze-logo.png';
	?>
	<style>
		/* =============================================
		   CREATYZE FWA — Settings page (escopo isolado)
		   ============================================= */
		.cz-fwa-page {
			max-width: 880px;
			margin: 24px auto 80px;
			font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
			color: #18181b;
		}
		.cz-fwa-page * { box-sizing: border-box; }

		/* Header com logo */
		.cz-fwa-header {
			display: flex;
			align-items: center;
			gap: 16px;
			padding: 24px 28px;
			background: linear-gradient(135deg, #fff 0%, #fafafa 100%);
			border: 1px solid #e4e4e7;
			border-radius: 16px;
			margin-bottom: 16px;
			position: relative;
			overflow: hidden;
		}
		.cz-fwa-header::after {
			content: "";
			position: absolute;
			top: -40%; right: -8%;
			width: 320px; height: 320px;
			background: radial-gradient(closest-side, rgba(142,17,86,0.10), transparent 70%);
			pointer-events: none;
		}
		.cz-fwa-header__logo {
			width: 44px;
			height: auto;
			flex-shrink: 0;
			position: relative;
			z-index: 1;
		}
		.cz-fwa-header__title {
			margin: 0;
			font-size: 22px;
			font-weight: 700;
			letter-spacing: -0.01em;
			color: #18181b;
			line-height: 1.2;
			position: relative;
			z-index: 1;
		}
		.cz-fwa-header__sub {
			margin: 2px 0 0;
			font-size: 12px;
			color: #71717a;
			text-transform: uppercase;
			letter-spacing: 0.18em;
			position: relative;
			z-index: 1;
		}
		.cz-fwa-header__sub strong { color: #8E1156; font-weight: 600; }

		/* Status */
		.cz-fwa-status {
			display: flex;
			align-items: center;
			gap: 12px;
			padding: 14px 18px;
			border-radius: 12px;
			font-size: 14px;
			margin-bottom: 16px;
		}
		.cz-fwa-status--ok {
			background: #f0fdf4;
			border: 1px solid #bbf7d0;
			color: #166534;
		}
		.cz-fwa-status--warn {
			background: #fffbeb;
			border: 1px solid #fcd34d;
			color: #92400e;
		}
		.cz-fwa-status__dot {
			width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0;
		}
		.cz-fwa-status--ok .cz-fwa-status__dot { background: #22c55e; box-shadow: 0 0 0 4px rgba(34,197,94,0.18); }
		.cz-fwa-status--warn .cz-fwa-status__dot { background: #f59e0b; box-shadow: 0 0 0 4px rgba(245,158,11,0.18); }
		.cz-fwa-status code {
			background: rgba(0,0,0,0.05);
			padding: 2px 8px;
			border-radius: 6px;
			font-size: 12px;
		}

		/* Card */
		.cz-fwa-card {
			background: #fff;
			border: 1px solid #e4e4e7;
			border-radius: 16px;
			padding: 24px 28px;
			margin-bottom: 14px;
		}
		.cz-fwa-card__title {
			margin: 0 0 4px;
			font-size: 16px;
			font-weight: 600;
			letter-spacing: -0.005em;
			padding-left: 12px;
			border-left: 3px solid #8E1156;
		}
		.cz-fwa-card__desc {
			margin: 0 0 18px 15px;
			font-size: 13px;
			color: #71717a;
		}

		/* Field */
		.cz-fwa-field { margin-bottom: 18px; }
		.cz-fwa-field:last-child { margin-bottom: 0; }
		.cz-fwa-field__label {
			display: block;
			font-size: 13px;
			font-weight: 600;
			color: #18181b;
			margin-bottom: 6px;
		}
		.cz-fwa-field input[type="text"],
		.cz-fwa-field input[type="url"],
		.cz-fwa-field textarea,
		.cz-fwa-field select {
			width: 100%;
			max-width: 520px;
			padding: 8px 12px;
			border: 1px solid #e4e4e7;
			border-radius: 8px;
			font-size: 14px;
			line-height: 1.4;
			color: #18181b;
			background: #fff;
			transition: border-color 150ms, box-shadow 150ms;
		}
		.cz-fwa-field input[type="text"]:focus,
		.cz-fwa-field input[type="url"]:focus,
		.cz-fwa-field textarea:focus,
		.cz-fwa-field select:focus {
			border-color: #8E1156;
			outline: none;
			box-shadow: 0 0 0 3px rgba(142,17,86,0.12);
		}
		.cz-fwa-field__hint {
			margin: 6px 0 0;
			font-size: 12px;
			color: #71717a;
		}
		.cz-fwa-field__hint code {
			background: #f4f4f5;
			padding: 1px 6px;
			border-radius: 4px;
			font-size: 11px;
		}

		/* Toggles list */
		.cz-fwa-toggles { display: flex; flex-direction: column; gap: 10px; }
		.cz-fwa-toggles label {
			display: flex;
			align-items: center;
			gap: 10px;
			font-size: 14px;
			cursor: pointer;
			color: #27272a;
		}
		.cz-fwa-toggles input[type="checkbox"] {
			width: 16px; height: 16px;
			accent-color: #8E1156;
		}

		/* Pages list */
		.cz-fwa-pages {
			max-height: 240px;
			overflow: auto;
			border: 1px solid #e4e4e7;
			border-radius: 10px;
			padding: 10px 14px;
			background: #fafafa;
		}
		.cz-fwa-pages label {
			display: flex;
			align-items: center;
			gap: 10px;
			padding: 4px 0;
			font-size: 13px;
			cursor: pointer;
		}
		.cz-fwa-pages label small { color: #a1a1aa; font-size: 11px; }
		.cz-fwa-pages input[type="checkbox"] { accent-color: #8E1156; }

		/* Submit row */
		.cz-fwa-submit {
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 16px;
			padding: 18px 0 0;
		}
		.cz-fwa-submit .button-primary {
			background: #8E1156;
			border-color: #8E1156;
			box-shadow: none;
			text-shadow: none;
			padding: 8px 22px;
			height: auto;
			font-size: 14px;
			border-radius: 8px;
		}
		.cz-fwa-submit .button-primary:hover,
		.cz-fwa-submit .button-primary:focus {
			background: #6b0b40;
			border-color: #6b0b40;
		}

		/* Footer */
		.cz-fwa-footer {
			margin-top: 28px;
			padding-top: 18px;
			border-top: 1px solid #e4e4e7;
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 12px;
			font-size: 12px;
			color: #71717a;
		}
		.cz-fwa-footer a { color: #8E1156; text-decoration: none; }
		.cz-fwa-footer a:hover { text-decoration: underline; }
		.cz-fwa-footer__left { display: flex; align-items: center; gap: 8px; }
		.cz-fwa-footer__left img { width: 18px; height: auto; opacity: 0.85; }

		/* WP color picker tweak — alinhar com nosso layout */
		.cz-fwa-card .wp-picker-container { display: inline-block; }

		/* Responsivo */
		@media (max-width: 600px) {
			.cz-fwa-page { margin: 16px 12px 60px; }
			.cz-fwa-header { padding: 18px 20px; }
			.cz-fwa-card { padding: 18px 20px; }
		}
	</style>

	<div class="cz-fwa-page">

		<header class="cz-fwa-header">
			<img class="cz-fwa-header__logo" src="<?php echo esc_url( $logo_url ); ?>" alt="Creatyze" />
			<div>
				<h1 class="cz-fwa-header__title"><?php esc_html_e( 'Botão WhatsApp', 'creatyze-fwa' ); ?></h1>
				<p class="cz-fwa-header__sub"><strong><?php esc_html_e( 'Creatyze', 'creatyze-fwa' ); ?></strong> · <?php esc_html_e( 'Marca e sistema, mesmo time', 'creatyze-fwa' ); ?></p>
			</div>
		</header>

		<?php settings_errors(); ?>

		<?php if ( $resolved ) : ?>
			<div class="cz-fwa-status cz-fwa-status--ok">
				<span class="cz-fwa-status__dot" aria-hidden="true"></span>
				<div style="flex:1;min-width:0;">
					<div><strong><?php esc_html_e( 'Link em uso:', 'creatyze-fwa' ); ?></strong> <code><?php echo esc_html( $resolved ); ?></code></div>
					<?php if ( $href_full !== $resolved ) : ?>
						<div style="margin-top:4px;font-size:12px;word-break:break-all;">
							<strong><?php esc_html_e( 'Com mensagem:', 'creatyze-fwa' ); ?></strong>
							<code style="font-size:11px;"><?php echo esc_html( $href_full ); ?></code>
						</div>
					<?php endif; ?>
				</div>
				<a href="<?php echo esc_url( $href_full ); ?>" target="_blank" rel="noopener noreferrer"
					style="white-space:nowrap;background:#22c55e;color:#fff;padding:6px 12px;border-radius:6px;font-size:12px;text-decoration:none;font-weight:600;">
					<?php esc_html_e( '↗ Testar', 'creatyze-fwa' ); ?>
				</a>
			</div>
		<?php else : ?>
			<div class="cz-fwa-status cz-fwa-status--warn">
				<span class="cz-fwa-status__dot" aria-hidden="true"></span>
				<span><?php esc_html_e( 'Nenhum número configurado ainda. Selecione uma fonte abaixo ou preencha o número personalizado.', 'creatyze-fwa' ); ?></span>
			</div>
		<?php endif; ?>

		<form action="options.php" method="post" novalidate>
			<?php settings_fields( 'creatyze_fwa_settings_group' ); ?>

			<!-- ============ CARD: CONTEÚDO ============ -->
			<section class="cz-fwa-card">
				<h2 class="cz-fwa-card__title"><?php esc_html_e( 'Conteúdo', 'creatyze-fwa' ); ?></h2>
				<p class="cz-fwa-card__desc"><?php esc_html_e( 'O que aparece pro visitante.', 'creatyze-fwa' ); ?></p>

				<div class="cz-fwa-field">
					<label class="cz-fwa-field__label" for="cz_fwa_tooltip"><?php esc_html_e( 'Texto do tooltip', 'creatyze-fwa' ); ?></label>
					<input type="text" id="cz_fwa_tooltip"
						name="<?php echo esc_attr( CREATYZE_FWA_OPTION_KEY ); ?>[tooltip_text]"
						value="<?php echo esc_attr( $settings['tooltip_text'] ); ?>" />
					<p class="cz-fwa-field__hint"><?php esc_html_e( 'Aparece quando o visitante passa o mouse no botão.', 'creatyze-fwa' ); ?></p>
				</div>

				<div class="cz-fwa-field">
					<label class="cz-fwa-field__label" for="cz_fwa_prefill"><?php esc_html_e( 'Mensagem pré-preenchida', 'creatyze-fwa' ); ?></label>
					<textarea id="cz_fwa_prefill" rows="3"
						name="<?php echo esc_attr( CREATYZE_FWA_OPTION_KEY ); ?>[prefill_text]"><?php echo esc_textarea( $settings['prefill_text'] ); ?></textarea>
					<p class="cz-fwa-field__hint"><?php esc_html_e( 'Texto que aparece pronto na conversa quando o visitante clica.', 'creatyze-fwa' ); ?></p>
					<p class="cz-fwa-field__hint" style="margin-top:8px;padding:8px 12px;background:#fffbeb;border:1px solid #fcd34d;border-radius:6px;color:#78350f;">
						<strong>⚠ <?php esc_html_e( 'Importante:', 'creatyze-fwa' ); ?></strong>
						<?php esc_html_e( 'O WhatsApp ignora quebras de linha em mensagens pré-preenchidas (decisão deles, não bug do plugin). Se digitar Enter, o plugin substitui por espaço pra manter as palavras separadas. Pra parágrafos, prefira pontuação ou frases curtas em sequência.', 'creatyze-fwa' ); ?>
					</p>
				</div>
			</section>

			<!-- ============ CARD: FONTE DO NÚMERO ============ -->
			<section class="cz-fwa-card">
				<h2 class="cz-fwa-card__title"><?php esc_html_e( 'Fonte do número', 'creatyze-fwa' ); ?></h2>
				<p class="cz-fwa-card__desc"><?php esc_html_e( 'De onde o plugin lê o link do WhatsApp.', 'creatyze-fwa' ); ?></p>

				<div class="cz-fwa-field">
					<label class="cz-fwa-field__label" for="cz_fwa_source"><?php esc_html_e( 'Origem', 'creatyze-fwa' ); ?></label>
					<select id="cz_fwa_source" name="<?php echo esc_attr( CREATYZE_FWA_OPTION_KEY ); ?>[link_source]">
						<option value="auto" <?php selected( $settings['link_source'], 'auto' ); ?>>
							<?php esc_html_e( 'Automático — JetEngine: info-de-contato → whatsapp_link', 'creatyze-fwa' ); ?>
						</option>

						<?php if ( ! empty( $jet_fields ) ) : ?>
							<optgroup label="<?php esc_attr_e( 'Campos do JetEngine', 'creatyze-fwa' ); ?>">
								<?php
								foreach ( $jet_fields as $f ) :
									$key     = 'jetengine:' . $f['slug'] . ':' . $f['field'];
									$preview = $f['value'];
									if ( function_exists( 'mb_strlen' ) && mb_strlen( $preview ) > 50 ) {
										$preview = mb_substr( $preview, 0, 47 ) . '…';
									} elseif ( strlen( $preview ) > 50 ) {
										$preview = substr( $preview, 0, 47 ) . '…';
									}
									$label = $f['slug'] . ' → ' . $f['field'];
									if ( '' !== $preview ) {
										$label .= ' (' . $preview . ')';
									}
									?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $settings['link_source'], $key ); ?>>
										<?php echo esc_html( $label ); ?>
									</option>
								<?php endforeach; ?>
							</optgroup>
						<?php endif; ?>

						<option value="custom" <?php selected( $settings['link_source'], 'custom' ); ?>>
							<?php esc_html_e( 'Personalizado — digitar manualmente', 'creatyze-fwa' ); ?>
						</option>
					</select>
					<p class="cz-fwa-field__hint">
						<?php esc_html_e( 'A lista mostra todos os campos das Options Pages do JetEngine, com prévia do valor atual.', 'creatyze-fwa' ); ?>
					</p>
				</div>

				<div class="cz-fwa-field" id="cz_fwa_custom_row">
					<label class="cz-fwa-field__label" for="cz_fwa_override"><?php esc_html_e( 'Número personalizado', 'creatyze-fwa' ); ?></label>
					<input type="text" id="cz_fwa_override"
						name="<?php echo esc_attr( CREATYZE_FWA_OPTION_KEY ); ?>[override_link]"
						value="<?php echo esc_attr( $settings['override_link'] ); ?>"
						placeholder="62 99905-5318" />
					<p class="cz-fwa-field__hint">
						<?php esc_html_e( 'Aceita qualquer formato. Exemplos:', 'creatyze-fwa' ); ?>
						<code>62 99905-5318</code> · <code>(62) 99905-5318</code> · <code>5562999055318</code> · <code>https://wa.me/...</code>
					</p>
				</div>
			</section>

			<!-- ============ CARD: APARÊNCIA ============ -->
			<section class="cz-fwa-card">
				<h2 class="cz-fwa-card__title"><?php esc_html_e( 'Aparência', 'creatyze-fwa' ); ?></h2>
				<p class="cz-fwa-card__desc"><?php esc_html_e( 'Como o botão aparece visualmente.', 'creatyze-fwa' ); ?></p>

				<div class="cz-fwa-field">
					<label class="cz-fwa-field__label" for="cz_fwa_color"><?php esc_html_e( 'Cor de fundo', 'creatyze-fwa' ); ?></label>
					<input type="text" id="cz_fwa_color"
						name="<?php echo esc_attr( CREATYZE_FWA_OPTION_KEY ); ?>[bg_color]"
						value="<?php echo esc_attr( $settings['bg_color'] ); ?>"
						class="cz-fwa-color-picker"
						data-default-color="#25d366" />
					<p class="cz-fwa-field__hint"><?php esc_html_e( 'Padrão: verde WhatsApp', 'creatyze-fwa' ); ?> <code>#25d366</code>.</p>
				</div>
			</section>

			<!-- ============ CARD: VISIBILIDADE ============ -->
			<section class="cz-fwa-card">
				<h2 class="cz-fwa-card__title"><?php esc_html_e( 'Visibilidade', 'creatyze-fwa' ); ?></h2>
				<p class="cz-fwa-card__desc"><?php esc_html_e( 'Onde o botão aparece (ou não).', 'creatyze-fwa' ); ?></p>

				<div class="cz-fwa-field">
					<label class="cz-fwa-field__label"><?php esc_html_e( 'Comportamento', 'creatyze-fwa' ); ?></label>
					<div class="cz-fwa-toggles">
						<label>
							<input type="checkbox" name="<?php echo esc_attr( CREATYZE_FWA_OPTION_KEY ); ?>[enable_pulse]" value="1"
								<?php checked( '1', $settings['enable_pulse'] ); ?> />
							<?php esc_html_e( 'Animação de pulso (chama atenção)', 'creatyze-fwa' ); ?>
						</label>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( CREATYZE_FWA_OPTION_KEY ); ?>[hide_mobile]" value="1"
								<?php checked( '1', $settings['hide_mobile'] ); ?> />
							<?php esc_html_e( 'Esconder em telas mobile (até 768px)', 'creatyze-fwa' ); ?>
						</label>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( CREATYZE_FWA_OPTION_KEY ); ?>[hide_desktop]" value="1"
								<?php checked( '1', $settings['hide_desktop'] ); ?> />
							<?php esc_html_e( 'Esconder em desktop (a partir de 769px)', 'creatyze-fwa' ); ?>
						</label>
					</div>
				</div>

				<div class="cz-fwa-field">
					<label class="cz-fwa-field__label"><?php esc_html_e( 'Esconder em páginas específicas', 'creatyze-fwa' ); ?></label>
					<?php if ( empty( $pages ) ) : ?>
						<p class="cz-fwa-field__hint"><em><?php esc_html_e( 'Nenhuma página criada ainda.', 'creatyze-fwa' ); ?></em></p>
					<?php else : ?>
						<div class="cz-fwa-pages">
							<?php foreach ( $pages as $page ) : ?>
								<label>
									<input type="checkbox"
										name="<?php echo esc_attr( CREATYZE_FWA_OPTION_KEY ); ?>[hidden_pages][]"
										value="<?php echo esc_attr( $page->ID ); ?>"
										<?php checked( in_array( (string) $page->ID, array_map( 'strval', $settings['hidden_pages'] ), true ) ); ?> />
									<span><?php echo esc_html( $page->post_title ); ?></span>
									<small>— <?php echo esc_html( $page->post_status ); ?></small>
								</label>
							<?php endforeach; ?>
						</div>
						<p class="cz-fwa-field__hint"><?php esc_html_e( 'O botão NÃO aparece nas páginas marcadas. Em branco = aparece em todas.', 'creatyze-fwa' ); ?></p>
					<?php endif; ?>
				</div>
			</section>

			<div class="cz-fwa-submit">
				<?php submit_button( __( 'Salvar alterações', 'creatyze-fwa' ), 'primary', 'submit', false ); ?>
				<span style="font-size:12px;color:#a1a1aa;"><?php echo esc_html( sprintf( __( 'Versão %s', 'creatyze-fwa' ), CREATYZE_FWA_VERSION ) ); ?></span>
			</div>
		</form>

		<details class="cz-fwa-card" style="margin-top:24px;">
			<summary style="cursor:pointer;font-size:13px;color:#71717a;outline:none;">
				<?php esc_html_e( 'Diagnóstico (avançado)', 'creatyze-fwa' ); ?>
			</summary>
			<div style="margin-top:16px;font-size:12px;color:#52525b;">

				<p style="margin:0 0 8px;"><strong><?php esc_html_e( 'Mensagem pré-preenchida (representação literal):', 'creatyze-fwa' ); ?></strong></p>
				<?php
				$prefill = $settings['prefill_text'];
				if ( '' === $prefill ) {
					echo '<p style="color:#a1a1aa;"><em>' . esc_html__( '(vazio)', 'creatyze-fwa' ) . '</em></p>';
				} else {
					$visible_prefill = strtr(
						$prefill,
						array(
							"\r\n" => "⏎\r\n",
							"\n"   => "⏎\n",
							"\r"   => "⏎\r",
						)
					);
					$has_newline = ( false !== strpos( $prefill, "\n" ) || false !== strpos( $prefill, "\r" ) );
					?>
					<pre style="background:#fafafa;border:1px solid #e4e4e7;border-radius:6px;padding:10px 14px;font-size:12px;line-height:1.5;white-space:pre-wrap;word-break:break-word;margin:0 0 6px;"><?php echo esc_html( $visible_prefill ); ?></pre>
					<p style="color:<?php echo $has_newline ? '#166534' : '#dc2626'; ?>;margin:0 0 12px;">
						<?php echo $has_newline
							? '✓ ' . esc_html__( 'Quebras de linha detectadas (símbolo ⏎). Plugin gera %0A no link. Se WhatsApp não renderizar, é limitação do app.', 'creatyze-fwa' )
							: '⚠ ' . esc_html__( 'Nenhuma quebra de linha na mensagem salva. Tente apagar e digitar novamente apertando Enter.', 'creatyze-fwa' );
						?>
					</p>
					<?php
				}
				?>

				<p style="margin:0 0 8px;"><strong><?php esc_html_e( 'Campos do JetEngine encontrados:', 'creatyze-fwa' ); ?></strong></p>
				<?php if ( empty( $jet_fields ) ) : ?>
					<p style="color:#dc2626;">⚠ <?php esc_html_e( 'Nenhuma options page do JetEngine foi detectada nas chaves wp_options conhecidas. Verifique se o JetEngine está ativo e se o link no campo personalizado é uma alternativa.', 'creatyze-fwa' ); ?></p>
				<?php else : ?>
					<table style="width:100%;border-collapse:collapse;font-family:monospace;font-size:11px;">
						<thead>
							<tr style="background:#fafafa;">
								<th style="text-align:left;padding:6px 10px;border-bottom:1px solid #e4e4e7;">option_name</th>
								<th style="text-align:left;padding:6px 10px;border-bottom:1px solid #e4e4e7;">slug</th>
								<th style="text-align:left;padding:6px 10px;border-bottom:1px solid #e4e4e7;">field</th>
								<th style="text-align:left;padding:6px 10px;border-bottom:1px solid #e4e4e7;">valor</th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $jet_fields as $f ) :
								$preview = $f['value'];
								if ( strlen( $preview ) > 60 ) {
									$preview = substr( $preview, 0, 57 ) . '…';
								}
								?>
								<tr>
									<td style="padding:4px 10px;border-bottom:1px solid #f4f4f5;color:#71717a;"><?php echo esc_html( $f['option_name'] ); ?></td>
									<td style="padding:4px 10px;border-bottom:1px solid #f4f4f5;"><?php echo esc_html( $f['slug'] ); ?></td>
									<td style="padding:4px 10px;border-bottom:1px solid #f4f4f5;color:#8E1156;"><?php echo esc_html( $f['field'] ); ?></td>
									<td style="padding:4px 10px;border-bottom:1px solid #f4f4f5;"><?php echo esc_html( $preview ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<p style="margin-top:10px;color:#71717a;">
						<?php esc_html_e( 'Se o campo que você quer não aparece aqui, o JetEngine pode estar usando armazenamento custom que o plugin ainda não reconhece. Use a opção "Personalizado" como fallback.', 'creatyze-fwa' ); ?>
					</p>
				<?php endif; ?>
			</div>
		</details>

		<footer class="cz-fwa-footer">
			<div class="cz-fwa-footer__left">
				<img src="<?php echo esc_url( $logo_url ); ?>" alt="" />
				<span><?php esc_html_e( 'Desenvolvido por', 'creatyze-fwa' ); ?>
					<a href="https://creatyze.com" target="_blank" rel="noopener noreferrer"><strong>Creatyze Studios</strong></a></span>
			</div>
			<div>
				<a href="https://creatyze.com" target="_blank" rel="noopener noreferrer">creatyze.com</a>
			</div>
		</footer>
	</div>
	<?php
}

/* =============================================================
 *  UNINSTALL
 * ============================================================= */

function creatyze_fwa_uninstall() {
	delete_option( CREATYZE_FWA_OPTION_KEY );
}
register_uninstall_hook( __FILE__, 'creatyze_fwa_uninstall' );
