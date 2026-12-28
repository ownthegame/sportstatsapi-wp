# SportStatsAPI Live Scores & League Tables (WordPress plugin)

Gutenberg blocks and shortcodes for the [SportStatsAPI](https://sportstatsapi.com/widgets/)
embeddable widgets: league tables, live scores, fixtures, results ticker, next match, team calendar, team form.

**WordPress.org:** https://wordpress.org/plugins/sportstatsapi-live-scores/

## Install

1. In WordPress: Plugins > Add New, search "SportStatsAPI Live Scores", Install and Activate (or upload the zip from the [latest release](https://github.com/ownthegame/sportstatsapi-wp/releases/latest)).
2. Settings > SportStatsAPI > Connect (free key).
3. Add a SportStatsAPI block in the editor, or use a shortcode.

See [PLAN.md](PLAN.md) for the architecture and roadmap, `readme.txt` for the
wordpress.org description.

## Development

```
composer install
composer lint   # PHPCS, WordPress coding standards
```

No JS build step: the editor script is plain `wp.element`.

## Release (no CI needed)

```
bin/build-zip.sh   # build/sportstatsapi-live-scores.zip, plugin files only (.distignore)
```

No GitHub Actions workflow is used or required. `.wordpress-org/` holds the
wordpress.org assets (banners, icons, screenshots); they go to SVN `/assets`,
never into the zip.

Published by SVN with the wordpress.org account `Modulout`; public right after
the commit, no review. An update (example 0.1.1), from an empty folder:

```
svn co https://plugins.svn.wordpress.org/sportstatsapi-live-scores svn
rsync -rc --delete build/sportstatsapi-live-scores/ svn/trunk/
cd svn && svn status      # new files (?): svn add, missing ones (!): svn rm
svn cp trunk tags/0.1.1
svn ci -m "Release 0.1.1" --username Modulout --no-auth-cache
```

The readme is sometimes edited on wordpress.org: compare `svn/trunk/readme.txt`
with ours before the rsync. Banners, icons and screenshots: `.wordpress-org/` to
`svn/assets/`, with `svn:mime-type` set (image/png, image/svg+xml).

License: GPL-2.0-or-later.
