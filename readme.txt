=== Google Events Importer ===
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 1.3.5
License: GPLv2 or later

Imports upcoming events from Google's event listings (via SerpApi) into The Events Calendar or ListingPro events, by keywords and countries.

== Description ==

* Keywords x countries (or cities) searches, e.g. "yoga in Ireland".
* "(online only)" after a country, e.g. "United States (online only)", imports only online events from it.
* Skips past events, duplicates and events already on the site.
* Topic filter: only titles containing a keyword or one of your extra words (keeps out concerts, quizzes...).
* Creates or reuses a venue for each event, sets the event's local time zone, cost, category and a "more info" link.
* Writes a short original summary (no copied descriptions) and a meta description for Rank Math or Yoast.
* Publish automatically or save as drafts; remove imported events automatically after they end
  (their address redirects to the events page).
* Schedule: weekly, every 3 days, daily or twice a day, with a monthly search limit that pauses the import.
* Test button: runs one search and shows what would be imported, without saving.

== Setup ==

1. Install and activate The Events Calendar (free), or use the ListingPro theme with its Events (detected automatically).
2. Create a free SerpApi account (https://serpapi.com) and copy your private API key.
3. Go to Events -> Import from Google (The Events Calendar) or Tools -> Import from Google (ListingPro), paste the key, choose keywords and countries, click Test, then Save.

== Remote control ==

On WordPress 6.9+ the plugin registers abilities (google-events-importer/get-settings, update-settings, run) so a connected assistant can configure and run the import for administrators.
