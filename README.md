# Infernal

Infernal is a zero-database, zero-build, zero-install CMS for publishing simple websites and blogs from flat files.
It reads content from the contents/ directory, parses Markdown, supports optional front matter metadata, and renders pages through a lightweight PHP class-based workflow.

## Features

- Flat-file content storage using .md files
- Front matter metadata such as title, date, author, categories, and tags
- Route-based rendering for the homepage, archive views, single entries, and content pages
- Theme-based rendering through the themes/ directory
- Full Markdown support through the bundled Parsedown library, including lists, code blocks, and tables
- Forgiving content reader: a plain Markdown file without any metadata is enough
- Drafts and archive pagination
- RSS feed, sitemap, tag and category pages, always up to date
- Built-in 404 rendering through the theme
- Query API to sort, limit, and navigate entries across collections
- No database, build step, or package manager required: copy the files and you are done

## Recent changes

The current codebase uses a small class-based bootstrap with dedicated responsibilities:

- autoload.php registers the autoloader and loads the core classes automatically.
- index.php boots the application, resolves the current route, and renders the response.
- Gatekeeper translates the request into a route array.
- Inferno dispatches the route to the correct template and data payload.
- Vault loads file-based content, parses metadata, and creates Entry objects.
- Entry wraps a single document with metadata and rendered content.
- Herald builds the RSS feed and the sitemap.
- Query fetches entries from one or more collections, with sorting, limits, and previous/next navigation.
- Scribe reads raw files, splits front matter from the body, and fills in missing metadata.
- Markdown converts content into HTML through Parsedown.
- The Infernal theme now provides dedicated templates for homepage, archive, single entry, page, and 404 views.

## Requirements

- PHP 8.0+ recommended
- Apache with mod_rewrite enabled
- A web server document root pointing to this project directory
- Read/write access to contents/ and themes/ if you plan to add content or customize templates

## Installation

1. Copy or clone this project into your web server document root.
2. Make sure Apache is allowed to serve the folder and that .htaccess rewrites are enabled.
3. Review config.ini and adjust the site title, subtitle, theme, and base_url values. The bundled theme is `infernal`: set `theme = infernal` unless you have added your own theme.
4. Add content files under contents/ using .md or .txt.
5. Open the site in your browser.

## Configuration

The main configuration file is config.ini.

Example:

```ini
site_title = Infernal
site_subtitle = a simple static CMS
theme = infernal
base_url = /infernal
entries_per_page = 24
collections = "blog"
site_url = https://example.com
```

### Settings

- site_title: Main site title displayed by the theme
- site_subtitle: Subtitle shown on the homepage
- theme: Theme folder name inside themes/
- base_url: Base URL used by templates and links
- entries_per_page: Number of entries per archive page (default: 24)
- collections: Comma-separated folders of contents/ announced in the feed, the sitemap, and tag pages (default: blog)
- site_url: Scheme and host used in the feed and the sitemap (default: taken from the request)

## Content format

Content files are stored in the contents/ directory as .md or .txt files.

Each file may start with optional front matter between --- delimiters:

```md
---
title: My first post
date: 2026-07-20
author: Example
categories: [news, updates]
tags: [php, cms]
---

# Hello world

This is the body of the entry.
```

New files are discovered automatically: uploading a file is all it takes to publish it. Every metadata field is optional:

- title: defaults to the leading `# Heading`, or else to the file name
- slug: defaults to a cleaned-up file name (`Mon été.md` becomes `mon-ete`)
- date: ISO (`2026-07-20`) or French (`20/07/2026`) format; an invalid date is ignored
- draft: set to `true` to hide the entry from archives and make its URL return a 404

Files starting with an underscore, such as `_config.md`, are never listed.

## Routing

The project uses URL rewriting rules from .htaccess to send requests through index.php.

Typical behavior is:

- / renders the homepage
- /section/ renders an archive view for the matching folder, and /section/?page=2 its next page
- /section/page-name renders a single entry or page view for the matching file
- /feed/ renders the RSS feed of the 20 latest entries, and /sitemap.xml the sitemap
- /tag/name/ and /category/name/ list matching entries
- Unknown routes fall back to the 404 template

## Project structure

```text
.
├── classes/               # Core PHP classes
│   ├── Codex.php          # INI configuration loader
│   ├── Entry.php         # Entry object wrapper for a content file
│   ├── Gatekeeper.php    # Route resolution from the request
│   ├── Herald.php        # RSS feed and sitemap
│   ├── Inferno.php       # Dispatch and template orchestration
│   ├── Invoker.php       # Rendering helper wrapper
│   ├── Markdown.php      # Markdown-to-HTML parser
│   ├── Query.php         # Entry queries: sorting, limits, previous/next
│   ├── Scribe.php        # Content file reader: front matter and defaults
│   └── Vault.php         # Content loading and content resolution
├── contents/              # Content entries (.md/.txt)
├── grimoire/              # Optional command-line tools
├── libs/                  # Bundled third-party code (Parsedown, MIT)
├── themes/                # Theme templates
├── autoload.php           # Application bootstrap and autoloader
├── config.ini             # Site configuration
├── index.php              # Application entry point
├── version.php            # Infernal version constant
└── .htaccess              # URL rewriting rules
```

## Theme customization

Themes live in themes/<theme-name>/ and can include:

- header.php
- footer.php
- homepage.php
- archive.php
- single.php
- page.php
- entry.php
- sidebar.php
- 404.php

To create a new theme, add a new folder under themes/ and update config.ini to use it.

### Templates per folder

A folder can use its own templates. Name them, without the .php extension, in the front matter of its `_config.md`:

```md
---
archive_template: news-archive
single_template: news-single
---
```

- archive_template: listing of the folder (default: `archive`)
- single_template: entries of the folder (default: `single`)

Both only apply to the folder itself, not to its subfolders. When the theme does not have the requested template, Infernal uses the default one.

### Archive template variables

archive.php receives `$title`, `$path`, `$entries` (the current page only), `$currentPage`, and `$pageCount`.

## Grimoire

The grimoire/ folder holds optional tools to run on your own computer, from the project root. The site never depends on them: uploading this folder is only useful for the online grimoire.

### Inquisitor

Tracks down duplicates, empty files, missing or invalid dates, missing images, and dead links. It never modifies anything.

```bash
php grimoire/inquisitor.php              # inspect everything
php grimoire/inquisitor.php blog widmo   # inspect some folders only
php grimoire/inquisitor.php --external   # also test links to other websites
```

### Shrinker

Reduces heavy JPEG, PNG, and WebP images without renaming them. It requires the PHP gd extension, and exif for JPEG files. GIF, BMP, and animated images are left untouched.

```bash
php grimoire/shrinker.php                # only show the possible gains
php grimoire/shrinker.php --apply        # replace the images
```

Images are limited to 1600 pixels, and those lighter than 300 KB are ignored: see --size, --quality, and --min. Originals are kept in grimoire/ashes/: copy them back to contents/ to undo.

### Online grimoire

Both tools can also run on the server, at /grimoire/. This page is closed until a password is set:

1. Upload the grimoire/ folder and open /grimoire/ over HTTPS.
2. Choose a password. Infernal displays a `grimoire_password` line, and saves nothing.
3. Add this line to config.ini.

Images are reduced in short batches to respect the time limits of web hosts. Links to other websites are only tested from the command line. Five wrong passwords lock the visitor out for 15 minutes. The grimoire/ folder must be writable by PHP.

To close the online grimoire, remove the line from config.ini, or the folder from the server.

## License

This project is distributed under the Apache License 2.0. See LICENSE for details.
The bundled Parsedown library is distributed under the MIT License. See libs/Parsedown-LICENSE.txt.
