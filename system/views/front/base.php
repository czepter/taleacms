<?php
/**
 * The frame of every page (Talea is themeless since 1.6): head, the header and footer site parts from the builder (or the
 * built-in ones), the content. The look comes from the design system and image/template.css. On a phone the navigation
 * opens via the Popover API (no JavaScript).
 *
 * @var Talea\Core\Settings $web
 * @var string $title  empty on the home page
 * @var array{main:bool, description:string, keywords:string, image:string, type:string, noindex:bool, build?:bool} $meta  build = a page from the builder (full-width sections)
 * @var string $content  ready-made HTML of the page content (page, news list, news item…)
 * @var string $notice  the notice bar of exceptions to the opening hours (2.10), or empty
 * @var callable(string): string $url
 * @var string $canonical
 * @var string $head  tags for <head> from Settings: SEO, structured data, tracking codes (always output before </head>)
 * @var string $foot   cookie bar and codes before </body> (always output)
 * @var string $language  language code of the displayed version of the site (cs, en…) for <html lang> and <html dir> (rtl for Arabic)
 * @var string $languages_html  ready-made language version switcher; empty if the site has a single language
 * @var bool $with_news  the News extension is enabled (links to RSS)
 * @var list<array{title:string, slug:string, intro:bool}> $pages  pages "in the menu" (the home page has an empty slug) – only for older templates
 * @var list<array{text:string, url:string, nove_okno:bool, deti:list<array<string, mixed>>, novinky?:bool}> $menu  main menu (Vzhled → Menu), items may have a submenu
 * @var list<array<string, mixed>> $menu_footer  footer menu (empty until the administrator builds it)
 * @var callable(list<array<string, mixed>>, string, string): string $menu_html  menu items as <li> (Core\Menu::html: items, page path, home page url)
 * @var array{header: ?string, footer: ?string} $parts  header and footer from the builder (Appearance → Site parts); null = the layout draws them
 * @var array<string, array{0: string, 1: string}> $part_marks  only on a page's builder canvas: comments around the header and the footer with the address of their builder (#116)
 */
$siteName = $web->get('site_name');
$path = (string) parse_url($canonical, PHP_URL_PATH);
$isActive = fn (string $link): bool => $link === '' ? $path === $url('') : ($path === $url($link) || str_starts_with($path, $url($link) . '/'));
$site = array_filter(['LinkedIn' => $web->get('social_linkedin'), 'Facebook' => $web->get('social_facebook'), 'Instagram' => $web->get('social_instagram'), 'YouTube' => $web->get('social_youtube'), 'X' => $web->get('social_x')]);
?>
<!doctype html>
<?php $dark = in_array($web->get('dark_mode'), ['auto', 'dark'], true); ?>
<html lang="<?= e($language ?? 'en') ?>"<?= Talea\Core\Language::dirAttribute($language ?? 'en') ?><?= $dark ? ' data-dark' : '' ?><?= $web->get('dark_mode') === 'dark' ? ' data-theme="dark"' : '' ?>>
<head>
<meta charset="utf-8">
<?php if (Talea\Front\SiteIdentity::hasThemeSwitcher($web)): // the script also sets the toolbar colour, so its tags come first ?>
<?= Talea\Front\SiteIdentity::themeColor($web) ?>
<script>try{var t=localStorage.getItem('tl-theme'),r=document.documentElement;if(t==='auto')r.removeAttribute('data-theme');else if(t==='light'||t==='dark')r.setAttribute('data-theme',t);else t='';if(t)document.querySelectorAll('meta[data-theme-colors]').forEach(function(m,i){m.content=m.getAttribute('data-theme-colors').split(' ')[t==='auto'?i:t==='dark'?1:0]})}catch(e){}</script>
<?php endif ?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php
$pageTitle = Talea\Core\SeoTitle::compose($web, (string) ($meta['seo_kind'] ?? 'other'), (string) $title, !empty($meta['own_title']), $meta['title_vars'] ?? []);
?>
<title><?= e($pageTitle) ?></title>
<?php if ($meta['description'] !== ''): ?>
<meta name="description" content="<?= e($meta['description']) ?>">
<?php endif ?>
<?php $robots = $web->bool('indexing') ? Talea\Core\Robots::meta((bool) $meta['noindex'], (string) ($meta['robots'] ?? ''), $web->get('seo_robots')) : ''; // with indexing off Seo::head prints the one robots tag ?>
<?php if ($robots !== ''): ?>
<meta name="robots" content="<?= e($robots === 'noindex' ? 'noindex, follow' : $robots) ?>">
<?php endif ?>
<?php $mainUrl = ($meta['canonical'] ?? '') !== '' ? $meta['canonical'] : $canonical; // an override is the address of the page, for sharing too ?>
<?php if (!$meta['noindex']): ?>
<link rel="canonical" href="<?= e($mainUrl) ?>">
<?php endif ?>
<meta property="og:type" content="<?= e($meta['type']) ?>">
<meta property="og:title" content="<?= e(($meta['share_title'] ?? '') !== '' ? $meta['share_title'] : ($title !== '' ? $title : $siteName)) ?>">
<meta property="og:site_name" content="<?= e($siteName) ?>">
<meta property="og:url" content="<?= e($mainUrl) ?>">
<?php if ($meta['image'] !== ''): ?>
<meta property="og:image" content="<?= e($meta['image']) ?>">
<?php endif ?>
<?php if ($with_news ?? true): ?>
<link rel="alternate" type="application/rss+xml" title="<?= e($siteName) ?> – <?= e(t('News')) ?>" href="<?= e($url('rss.xml')) ?>">
<?php endif ?>
<link rel="stylesheet" href="<?= e($url('image/template.css')) ?>?v=<?= e(TALEA_VERSION) ?>">
<?= $head ?>
</head>
<body>
<a class="skip" href="#main"><?= e(t('Skip to content')) ?></a>
<?= $notice ?? '' ?>
<?= $part_marks['header'][0] ?? '' ?>
<?php if (($parts['header'] ?? null) !== null): ?>
<?= $parts['header'] ?>
<?php else: ?>
<header class="header">
	<div class="wrap header-wrap">
		<a class="logo" href="<?= e($url('')) ?>"<?= $isActive('') ? ' aria-current="page"' : '' ?>><?php if ($web->get('logo') !== ''): ?><img src="<?= e(preg_match('#^(https?:)?/#', $web->get('logo')) ? $web->get('logo') : $url($web->get('logo'))) ?>" alt="<?= e($siteName) ?>"><?php else: ?><?= e($siteName) ?><?php endif ?></a>
		<button class="menu-btn" type="button" popovertarget="navigation" aria-label="<?= e(t('Menu')) ?>"><span aria-hidden="true"></span></button>
		<nav class="navigation" id="navigation" popover aria-label="<?= e(t('Main navigation')) ?>">
			<ul>
				<?= $menu_html($menu, $path, $url('')) ?>
			</ul>
			<?= $languages_html ?? '' ?>
		</nav>
	</div>
</header>
<?php endif ?>
<?= $part_marks['header'][1] ?? '' ?>
<main id="main" class="<?= empty($meta['build']) ? 'wrap content' : 'build' ?>">
<?= $content ?>
</main>
<?= $part_marks['footer'][0] ?? '' ?>
<?php if (($parts['footer'] ?? null) !== null): ?>
<?= $parts['footer'] ?>
<?php else: ?>
<footer class="footer">
	<div class="wrap footer-wrap">
		<div>
			<strong><?= e($siteName) ?></strong>
<?php if ($web->get('site_description') !== ''): ?>
			<p><?= e($web->get('site_description')) ?></p>
<?php endif ?>
<?php if ($web->get('footer_text') !== ''): ?>
			<p><?= e($web->get('footer_text')) ?></p>
<?php endif ?>
<?php if (($companyEmail = $web->get('company_email')) !== ''): $companyEmailHref = Talea\Core\Mail::mailtoAddress($companyEmail); ?>
			<p><?= $companyEmailHref !== '' ? '<a href="mailto:' . e($companyEmailHref) . '">' . e($companyEmail) . '</a>' : e($companyEmail) ?></p>
<?php endif ?>
		</div>
		<nav aria-label="<?= e(t('Footer links')) ?>">
			<ul>
<?php $surface = []; foreach ($menu_footer as $p) { $surface[] = ['children' => []] + $p; array_push($surface, ...$p['children']); } // no expanding in the footer ?>
				<?= $menu_html($surface, $path, $url('')) ?>
<?php foreach ($site as $networkName => $networkUrl): ?>
				<li><a href="<?= e($networkUrl) ?>" rel="me noopener" target="_blank"><?= e($networkName) ?></a></li>
<?php endforeach ?>
			</ul>
		</nav>
		<p class="footer-copy">&copy; <?= date('Y') ?> <?= e($siteName) ?></p>
	</div>
</footer>
<?php endif ?>
<?= $part_marks['footer'][1] ?? '' ?>
<?= $foot ?>
</body>
</html>
