CREATE TABLE pages (
    tx_mignutiseo_keyword varchar(255) DEFAULT '' NOT NULL,
    tx_mignutiseo_skip smallint(5) unsigned DEFAULT '0' NOT NULL
);

CREATE TABLE tx_mignutiseo_result (
    uid int(11) unsigned NOT NULL auto_increment,
    page int(11) unsigned DEFAULT '0' NOT NULL,
    page_default int(11) unsigned DEFAULT '0' NOT NULL,
    sys_language_uid int(11) DEFAULT '0' NOT NULL,
    score int(11) DEFAULT '0' NOT NULL,
    status varchar(8) DEFAULT '' NOT NULL,
    problems int(11) DEFAULT '0' NOT NULL,
    improvements int(11) DEFAULT '0' NOT NULL,
    source varchar(16) DEFAULT '' NOT NULL,
    state varchar(40) DEFAULT '' NOT NULL,
    checks mediumtext,
    analyzed int(11) unsigned DEFAULT '0' NOT NULL,

    PRIMARY KEY (uid),
    UNIQUE KEY page (page),
    KEY page_default (page_default)
);

# Detail pages of records (study programmes, news …, see Classes/Analysis/RecordPages.php): one row per URL.
# record_key = sha1(site | source | URL); record_table / record_uid are empty for URLs from the XML sitemap.
CREATE TABLE tx_mignutiseo_record (
    uid int(11) unsigned NOT NULL auto_increment,
    record_key varchar(40) DEFAULT '' NOT NULL,
    site varchar(64) DEFAULT '' NOT NULL,
    record_source varchar(64) DEFAULT '' NOT NULL,
    record_table varchar(64) DEFAULT '' NOT NULL,
    record_uid int(11) unsigned DEFAULT '0' NOT NULL,
    detail_page int(11) unsigned DEFAULT '0' NOT NULL,
    sys_language_uid int(11) DEFAULT '0' NOT NULL,
    url varchar(2048) DEFAULT '' NOT NULL,
    title varchar(255) DEFAULT '' NOT NULL,
    seo_title varchar(255) DEFAULT '' NOT NULL,
    description text,
    score int(11) DEFAULT '0' NOT NULL,
    status varchar(8) DEFAULT '' NOT NULL,
    problems int(11) DEFAULT '0' NOT NULL,
    improvements int(11) DEFAULT '0' NOT NULL,
    source varchar(16) DEFAULT '' NOT NULL,
    state varchar(40) DEFAULT '' NOT NULL,
    fetch_error varchar(32) DEFAULT '' NOT NULL,
    checks mediumtext,
    analyzed int(11) unsigned DEFAULT '0' NOT NULL,

    PRIMARY KEY (uid),
    UNIQUE KEY record_key (record_key),
    KEY site (site, record_source)
);

# Redirect assistant (WORD-170): open redirect suggestions for addresses that lead nowhere since a page was deleted,
# hidden or moved to another site. One row per address; removed when a redirect exists, the editor dismisses it or the
# page is reachable again. record_table / record_uid are prepared for record detail pages.
CREATE TABLE tx_mignutiseo_redirect_hint (
    uid int(11) unsigned NOT NULL auto_increment,
    crdate int(11) unsigned DEFAULT '0' NOT NULL,
    cruser int(11) unsigned DEFAULT '0' NOT NULL,
    site varchar(64) DEFAULT '' NOT NULL,
    page int(11) unsigned DEFAULT '0' NOT NULL,
    sys_language_uid int(11) DEFAULT '0' NOT NULL,
    record_table varchar(64) DEFAULT 'pages' NOT NULL,
    record_uid int(11) unsigned DEFAULT '0' NOT NULL,
    title varchar(255) DEFAULT '' NOT NULL,
    source_host varchar(255) DEFAULT '' NOT NULL,
    source_path varchar(2000) DEFAULT '' NOT NULL,
    reason varchar(16) DEFAULT '' NOT NULL,
    links int(11) unsigned DEFAULT '0' NOT NULL,
    target varchar(2000) DEFAULT '' NOT NULL,

    PRIMARY KEY (uid),
    KEY site (site),
    KEY page (page)
);

# WORD-171 (Pro): more keyphrases per page; internal links, text and frequent terms per checked page record.
CREATE TABLE pages (
    tx_mignutiseo_keyphrases text
);

CREATE TABLE tx_mignutiseo_linkgraph (
    uid int(11) unsigned NOT NULL auto_increment,
    page int(11) unsigned DEFAULT '0' NOT NULL,
    record_key varchar(40) DEFAULT '' NOT NULL,
    page_default int(11) unsigned DEFAULT '0' NOT NULL,
    sys_language_uid int(11) DEFAULT '0' NOT NULL,
    site varchar(255) DEFAULT '' NOT NULL,
    targets text,
    paths mediumtext,
    terms varchar(1000) DEFAULT '' NOT NULL,
    body mediumtext,
    source varchar(16) DEFAULT '' NOT NULL,
    updated int(11) unsigned DEFAULT '0' NOT NULL,

    PRIMARY KEY (uid),
    UNIQUE KEY page_record (page, record_key),
    KEY site_lang (site(100), sys_language_uid),
    KEY page_default (page_default)
);
