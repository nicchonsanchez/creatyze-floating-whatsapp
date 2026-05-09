=== Creatyze — Botão flutuante de WhatsApp ===
Contributors: creatyze
Requires at least: 5.8
Tested up to: 6.6
Requires PHP: 7.4
Stable tag: 1.9.2
License: GPL-2.0+
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Botão flutuante de WhatsApp com tooltip, mensagem pré-preenchida e cor configurável. Lê o número da JetEngine Options Page "Info de Contato".

== Description ==

Adiciona um botão flutuante de WhatsApp no canto inferior direito de todas as páginas. Lê o número automaticamente da JetEngine Options Page "Info de Contato" (campo `whatsapp_link`) — quando você atualiza o número no painel, o botão pega sozinho.

**Funcionalidades:**

* Sincronização automática com JetEngine
* Tooltip configurável que aparece no hover
* Mensagem pré-preenchida na conversa do WhatsApp (qualifica lead)
* Cor de fundo personalizável (color picker)
* Animação de pulso opcional
* Sobrescrever número manualmente
* Esconder em páginas específicas
* Esconder em mobile ou desktop separadamente
* Respeita `prefers-reduced-motion`

== Installation ==

1. Painel do WP → Plugins → Adicionar novo → Enviar plugin
2. Selecione o arquivo `creatyze-floating-whatsapp.zip` → Instalar agora
3. Ativar plugin
4. Vá em Configurações → Botão WhatsApp pra ajustar texto, cor, comportamento

Se o número não aparecer, confira:
* Se a JetEngine Options Page "Info de Contato" tem o campo `whatsapp_link` preenchido
* Ou use o campo "Sobrescrever link" pra colar o `https://wa.me/55...` manualmente

== Frequently Asked Questions ==

= De onde vem o número do WhatsApp? =

Por padrão, o plugin lê o campo `whatsapp_link` da JetEngine Options Page com slug `info-de-contato`. Se você usar outro plugin de options page, basta colar o link no campo "Sobrescrever link" das configurações.

= O botão aparece em todas as páginas? =

Sim, em todas as páginas e posts do site, exceto as páginas marcadas em "Esconder em páginas específicas".

= Funciona com mensagem pré-preenchida? =

Sim. Configure o texto em "Mensagem pré-preenchida" e ele aparece pronto na conversa quando o visitante clica.

== Changelog ==

= 1.9.2 =
* Encoder do text agora mimica JavaScript encodeURIComponent (não encoda ! * ' ( ) ~). Algumas versões do WhatsApp parser respondem diferente ao output do encodeURIComponent vs PHP rawurlencode — essa mudança aumenta compatibilidade

= 1.9.1 =
* Aviso explícito na settings page: WhatsApp ignora quebras de linha em mensagens pré-preenchidas (limitação oficial do WA, não bug do plugin). Plugin substitui por espaço pra evitar palavras coladas.

= 1.9.0 =
* Workaround pra bug conhecido do WhatsApp Web/app que ignora %0A E cola caracteres sem espaço ("Olá!\nMundo" virava "Olá!Mundo"). O plugin agora insere um espaço antes de cada quebra de linha, garantindo que palavras nunca colem mesmo se o WA strippar a quebra

= 1.8.0 =
* Status bar agora mostra o href COMPLETO (link wa.me + ?text= encoded) — facilita ver visualmente se o %0A está saindo correto
* Botão verde "↗ Testar" no canto direito do status abre o link direto numa aba nova, sem precisar ir no site

= 1.7.0 =
* Normalização de line endings: navegadores que enviam \r\n (Windows-style) eram convertidos pra %0D%0A no link, e o WhatsApp ignorava o carriage return — agora normaliza pra \n antes do encode (%0A) e a quebra de linha é interpretada corretamente
* Aplicado tanto no salvar (sanitize) quanto no renderizar (build_href)

= 1.6.0 =
* Animação de pulso refeita como ripple effect: halo na cor do botão expande pra fora num ciclo de 2s, bem mais visível que o pulse sutil anterior
* O halo respeita a cor escolhida no color picker (converte hex pra rgb dinamicamente)
* Continua respeitando prefers-reduced-motion

= 1.5.0 =
* Leitura do JetEngine muito mais robusta — tenta 5 prefixos de option key (com underline e hífen, "_pages_" e direto), API moderna, função pública livre, e como último recurso varre wp_options atrás do slug
* Painel de diagnóstico colapsável no rodapé da settings page mostra exatamente quais options keys o plugin encontrou — facilita debug quando a leitura falha
* Cada campo descoberto inclui o option_name original (útil pra ver em qual chave o JetEngine guardou)

= 1.4.0 =
* Settings page redesenhada com identidade Creatyze: logo no header, cards seccionais, botão magenta, footer assinado
* Notificações de outros plugins (WP Rocket, Wordfence, etc) ocultas só na settings page do plugin pra deixar a tela limpa
* Logo Creatyze adicionada como asset (assets/creatyze-logo.png)
* Color picker e checkboxes alinhados à paleta da marca

= 1.3.0 =
* Normalizador automático de número: aceita qualquer formato (62 99905-5318, (62) 99905-5318, 5562999055318, URL wa.me, etc) e converte pra link wa.me válido
* Aplicado tanto no campo "Personalizado" quanto na leitura do JetEngine

= 1.2.0 =
* Dropdown lista todos os campos das Options Pages do JetEngine com prévia do valor — Caroline escolhe da lista em vez de digitar
* Toggle no admin entre Auto / JetEngine field / Personalizado

= 1.1.0 =
* Settings page completa em Configurações → Botão WhatsApp
* Tooltip configurável (default "Fale comigo no WhatsApp")
* Mensagem pré-preenchida via parâmetro `?text=`
* Color picker pra cor de fundo
* Sobrescrever número manualmente
* Esconder em páginas específicas
* Toggles de animação pulse, mobile, desktop
* Filtros `creatyze_fwa_link` e `creatyze_fwa_should_render` pra extensibilidade

= 1.0.0 =
* Versão inicial: botão flutuante lendo do JetEngine
