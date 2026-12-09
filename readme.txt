=== LOW Dealer Locator ===
Contributors: TODO_FILL_IN
Tags: dealer locator, store locator, zip code, map, leaflet
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 0.3.27
License: TODO_FILL_IN
License URI: TODO_FILL_IN

Attach a service area to dealer records and show them on a map visitors can search.

== Description ==

LOW Dealer Locator attaches a service area to dealer records, publishes
those dealers as JSON at
https://alliance360.southeastpropane.org/wp-json/low-dealer-locator/v1/dealers,
and shows a
map locator. A visitor can search by zip code, address, or their current
location. A dealer who lists the zip, covers the point with a radius, or
serves that state is shown first. If none do, the locator shows the nearest
dealers by distance.

* Choose which post types are dealers, or register a Dealer Locator post type.
* Give each dealer a radius, US states, zip codes, or any combination. Zip
  codes can also be imported from a CSV file.
* Read contact, address, and coordinate values from the plugin's own fields,
  custom post meta, ACF fields, or core post fields. A one-line full address
  can replace the separate street, city, state, and ZIP.
* Look up coordinates from a dealer's address when the dealer is saved.
* Serve a public JSON list of published dealers that have map coordinates. Dealers with no latitude and longitude are listed on the Geocoding tab instead.
* Search by zip, street address, or the visitor's location. Use my location
  puts the zip it found in the search field, or the coordinates when the zip
  lookup does not succeed.
* Show dealers who serve the search first, then the nearest dealers, with
  distance in miles or kilometers. A visitor can choose 5, 10, 25, or 50
  nearest dealers. Changing Show updates the current search.
* Dealer names show characters such as & instead of HTML codes.
* Place the locator with a shortcode, a block, or a widget.
* On a dealer, [low_dealer_service_area] shows a Dealer Service Area button to
  logged-in people whose role is selected on the General tab. The button opens
  radius, states, zip codes, and latitude and longitude when this plugin
  stores the coordinates. The form stays closed until that button is clicked.
* The Embed tab has a two-line snippet for another website. That snippet loads https://alliance360.southeastpropane.org/embed.js, which adds the locator. The frame starts at a height based on the page width, then matches the locator after it loads.
* Hover a dealer pin to see the dealer name. Click a dealer pin to open that
  dealer's name, address, phone, email, and website. Distance is included
  after a search.
* Dealer pins can be a colored circle, the standard map pin, or one uploaded
  image. The uploaded image size is 16 to 128 pixels on the longest side.
  OpenStreetMap does not publish other marker icons.
* Hover or click the searched marker to see the zip, address, or coordinates
  that were searched. Its color is set separately from the dealer pin color.
* Draw the map with the bundled Leaflet library and a configurable tile URL.
  The default tiles are OpenStreetMap.
* Check for updates from GitHub releases on the Plugins screen.

== Installation ==

1. Activate the plugin.
2. Open Settings > Dealer Locator. Select the post types that hold dealers, or
   check "Create a Dealer Locator post type". The Instructions tab has the
   full guide.
3. Edit a dealer and set the Service area box: a radius, checked states, zip
   codes, or any combination. Zip codes can also be imported on the Import tab.
4. Add the locator with the shortcode `[low_dealer_locator]`, the Dealer
   Locator block, or the Dealer Locator widget.
5. Optional. Put `[low_dealer_service_area]` in a dealer's content. On the
   General tab, choose the roles that can see the Dealer Service Area button
   and save the form.

== Frequently Asked Questions ==

= How does a dealer define a service area? =

Open the dealer and use the Service area box. A visitor matches when any of
these apply:

* The radius covers the search point. Enter a distance in the unit from the
  Locator tab, up to 500 miles. Leave it blank for no radius. The dealer needs
  map coordinates for a radius to match.
* A checked US state contains the visitor zip. Address searches match a state
  when the lookup includes one. Use my location does the same when the Locator
  option "Match zip codes and states" is checked. Uncheck it to match only a
  radius, then the closest dealers. Canadian provinces are not available.
* The zip is in the dealer's zip list.

The same fields are available on the front end with `[low_dealer_service_area]`.
See "How do I edit a service area on the front end?" below.

A dealer can use one of these or more than one. The zip list and a checked
state still match when the dealer has no map coordinates.

= How do I import zip codes with a CSV? =

Open Settings > Dealer Locator and use the Import tab. The file needs a header
row with the columns `dealer` and `zip`. The dealer column is a post ID or an
exact title. Put one zip on each row, or several zips in one cell separated by
commas, spaces, or semicolons.

Add to existing zips merges the file into the zips already stored for those
dealers. Replace existing zips for dealers in this file overwrites the stored
zips of dealers who appear in the file, and it requires the confirmation
checkbox. Dealers who are not in the file are left unchanged. Values that are
not valid zip codes are skipped.

= How do I map my existing custom or ACF fields? =

Open the Field Mapping tab. For each dealer post type, point email, website,
phone, street, city, state, zip, full address, latitude, and longitude at a
plugin field, a custom field (post meta), an ACF field, or a core post field.
The dealer name is always the post title.

A full address is one line, such as 7617 Duncan Bridge Rd. Cleveland, GA 30528.
Check "Use this address instead of Street, City, State, and ZIP when it has a
value" when that line is the physical location. The map, the popup, and
coordinate lookup then use it. An empty full address leaves the separate
address fields in place. Save each dealer again so existing coordinates are
looked up from the full address.

Mapping is read-only. The plugin reads the mapped meta, ACF, and core values
when it builds the locator. The Dealer Details box and the geocoder write only
the plugin's own fields.

= Why is a dealer missing from distance results? =

Distance results include only dealers that have numeric latitude and longitude.
The public dealers JSON also leaves those dealers out. The Geocoding tab keeps
a running list of published dealers with no map coordinates. On the Dealer
Locator settings screen and on dealer list screens, Administrators see a
notice naming them. The notice can be closed, and it stays closed until that
list of dealers changes.

Coordinates are looked up from the address when the dealer is saved. Check
"Don't auto-geocode this dealer (use the coordinates entered here)" to keep
the latitude and longitude you entered. A dealer can still match a listed zip
or a checked state without coordinates. A radius cannot, because that match
uses distance from the dealer's address.

= Does the address lookup need a paid service? =

No. The default geocoder is the public Nominatim service at
nominatim.openstreetmap.org. It is meant for light use. Dealer addresses are
sent when a dealer is saved, and visitor addresses or zip codes that are not
in the local centroid table are sent from the server during a search. You can
replace the geocoder URL on the Geocoding tab.

= What is the JSON format? =

GET
https://alliance360.southeastpropane.org/wp-json/low-dealer-locator/v1/dealers
returns published dealers that have a service location: coordinates, an
address ZIP, zip codes, a radius, or at least one state. A dealer with only
a name is left out. Drafts and password-protected dealers are left out too.
`lat` and `lng` are null when the dealer has no coordinates.

The response looks like this:

    {
      "dealers": [
        {
          "id": 42,
          "name": "Example Dealer",
          "email": "dealer@example.com",
          "website": "https://example.com",
          "phone": "555-0100",
          "address": {
            "street": "1 Main Street",
            "city": "Austin",
            "state": "TX",
            "zip": "78701"
          },
          "lat": 30.2672,
          "lng": -97.7431,
          "zip_codes": ["78701", "78702"],
          "service_radius": 25,
          "service_states": ["TX"]
        }
      ]
    }

`lat` and `lng` are null when the dealer has no coordinates. `zip_codes` is
the dealer's zip list. `service_radius` is the radius in miles, or null when
the dealer has none. `service_states` is a list of USPS abbreviations.

= What shortcode options are there? =

`[low_dealer_locator]`

`[low_dealer_locator height="600" zoom="10"]`

`[low_dealer_locator sticky_offset="80"]`

`[low_dealer_locator sticky="0"]`

`[low_dealer_service_area]`

`[low_dealer_service_area id="123"]`

`height` is the map height in pixels, from 200 to 1200. `zoom` is the default
zoom, from 1 to 18. Leave either one out, or pass a value outside that range,
and the locator uses the map height and default zoom from the Locator tab.
The Dealer Locator block and widget accept the same two values. On a wide
screen the results list can grow with the page, and the map stays in view
while that list scrolls. `sticky_offset` is extra space in pixels under a
fixed header (0 to 400). `sticky="0"` keeps the map in place.

The Embed tab under Settings > Dealer Locator has code to paste on another
website. A static script on this site adds the locator. That page shows only
the locator and uses the Locator tab. The frame starts at a height based on
the page width, then matches the locator after it loads.

`id` is the dealer post ID. `post_id` is accepted as the same attribute.
Leave both out when the shortcode is in that dealer's content. Another plugin
can call `do_shortcode()` after this plugin has loaded. The
`low_dl_service_area_post_id` filter can supply the dealer ID, and
`low_dl_service_area_return_url` can supply the page to open after saving.

= How do I edit a service area on the front end? =

Put `[low_dealer_service_area]` in the content of a dealer. A logged-in person
whose role is selected under Dealer Service Area on the General tab sees a
Dealer Service Area button. The button opens the radius, states, zip codes,
and, when this plugin stores them, latitude and longitude. Save service area
stores them with the same rules as the dealer editor. Other visitors do not
see the button.

Another plugin can use `[low_dealer_service_area id="123"]` when the page
being viewed is not the dealer. Saving returns the editor to the page that
showed the form. On any other post, an editor who leaves the id out sees a
note that the shortcode belongs on a dealer.

= How do plugin updates work? =

On the Plugins screen, choose Check for updates. WordPress installs a GitHub
release only when its version is newer than the installed plugin. Publish the
release with a tag such as v0.3.1. Do not upload that GitHub zip through
Plugins, Add New. WordPress would place it in a second folder named after the
tag instead of replacing this plugin.

= How do I stop the plugin from deleting data? =

On the General tab, "Delete all plugin data when the plugin is deleted" is
off by default. Leave it off. Deleting the plugin then leaves the tables,
settings, dealer fields, and transients in place. Turning it on removes that
plugin data on uninstall. Dealer posts themselves are never deleted.

= Why don't scheduled geocoding or the zip data load run? =

Geocoding runs on the WP-Cron hook `low_dl_process_geo_queue`. If the bundled
zip centroid table still needs to be loaded after activation, that work is
scheduled on `low_dl_load_centroids`. Neither scheduled event runs while
WP-Cron is disabled, unless a server cron job requests `wp-cron.php`.

Reactivating the plugin loads the zip centroid table during activation, so
that load does not wait on WP-Cron. Scheduled geocoding still waits for its
cron event.

= What if my site is behind a proxy or CDN and address searches are rate limited together? =

Address searches that need the geocoder are limited per IP. The plugin reads
that IP from `REMOTE_ADDR`. When every visitor shares the proxy's address,
they share one limit. The `low_dl_client_ip` filter receives that address, or
`unknown` when it is not a valid IP, and may return the visitor IP the limit
should use.

== Developer Hooks ==

Filters:

* `low_dl_dealer_cpt_args` - Filters the arguments used to register the
  dealer_locator post type.
* `low_dl_dealers_data` - Filters the published dealer list before it is
  cached for the JSON endpoint.
* `low_dl_cache_ttl` - Filters how many seconds that list stays cached. The
  default is 12 hours.
* `low_dl_response_max_age` - Filters the Cache-Control max-age on the dealers
  response. The default is 300 seconds.
* `low_dl_geocoder_user_agent` - Filters the User-Agent sent with geocoder
  requests.
* `low_dl_search_rate_limit` - Filters the per-IP limit for remote geocoding
  during search. The default array is `max` 10 and `window` 60 seconds.
* `low_dl_client_ip` - Filters the IP address used for that rate limit. The
  default is taken from `REMOTE_ADDR`.

Actions:

* `low_dl_zips_saved` - Fires after a dealer's zip codes are saved. Receives
  the post ID and the stored zip codes.
* `low_dl_details_saved` - Fires after the plugin saves its own dealer detail
  fields. Receives the post ID.

== Third-Party Services and Privacy ==

Map tiles are requested by each visitor's browser from the configured tile
server. The default is tile.openstreetmap.org. The visitor's IP address and
the requested map area are sent to that server. See the
OpenStreetMap tile usage policy
(https://operations.osmfoundation.org/policies/tiles/) and the
OpenStreetMap Foundation privacy policy
(https://osmfoundation.org/wiki/Privacy_Policy).

Address geocoding sends dealer addresses, in the background when a dealer is
saved, to the configured geocoder. Visitor-typed addresses, and zip codes that
are not in the local centroid table, are sent from the server during a search.
The default geocoder is Nominatim at nominatim.openstreetmap.org. Each request
uses a User-Agent that contains the site name, the site URL, and the contact
email from the Geocoding tab, or the site admin email when that field is
empty. See the Nominatim usage policy
(https://operations.osmfoundation.org/policies/nominatim/).

Coordinates from "Use my location" are sent to this site's own search
endpoint. While "Match zip codes and states" is checked on the Locator tab,
this server also sends those coordinates to the geocoder to find the zip and
state. The plugin does not store them. Uncheck that option to keep the
coordinates on this site and match only a radius. The plugin sets no cookies.

If you use another geocoder or tile provider, review that provider's terms and
privacy policy. The public OpenStreetMap tile and Nominatim services are for
light use.

== Credits ==

* Leaflet, BSD-2-Clause license: https://leafletjs.com
* OpenStreetMap contributors. Map data is © OpenStreetMap contributors and is
  available under the Open Database License:
  https://www.openstreetmap.org/copyright
* Nominatim, for the default address geocoder.
* US Census Bureau ZIP Code Tabulation Area Gazetteer, public domain, for the
  bundled zip centroid table.

ZCTAs approximate zip codes and do not cover every USPS zip code. A zip that
is not in the table is looked up through Nominatim.

== Developer hooks ==

A site snippet can change which dealers are returned. These hooks do not add Toolset or membership behavior.

`low_dl_query_args` receives the dealer `WP_Query` arguments and the context (`post_types`, `request`, `source`). It runs immediately before the query. Return an array. Any other return value is discarded.

`low_dl_cache_key` receives the transient name, the context, and the final query arguments. The default name includes `low_dl_data_version` and a hash of those arguments, so two filtered queries do not share a transient.

`low_dl_dealers` receives the mapped dealer rows, the context, and the final query arguments. It runs before the list is cached. Return an array. Any other return value is discarded.

    add_filter(
        'low_dl_query_args',
        static function ( $args ) {
            $args['post__in'] = array( 123 );
            return $args;
        }
    );

Saving, trashing, or deleting a dealer increments `low_dl_data_version`. The next request builds a new list. Clear dealer cache on the General tab does the same.

== Embed script ==

Paste this on another website:

    <div class="low-dl-embed" style="width:100%;min-height:560px"></div>
    <script async src="https://alliance360.southeastpropane.org/embed.js"></script>

WordPress serves that URL from assets/embed.js. It is public, does not need
a login, and keeps the same address. Cache-Control is public, max-age=3600,
stale-while-revalidate=86400, with an ETag so browsers can 304. Keep the
file backward compatible. A breaking change is published as embed.v2.js,
and embed.js is left alone.

On a two-column embed (720px and up), the host page tells the iframe how far
the frame has scrolled so the map can stay in view next to a long results
list. If the host site has a fixed header, set data-sticky-offset to that
header height in pixels:

    <div class="low-dl-embed" data-sticky-offset="60" style="width:100%;min-height:560px"></div>
    <script async src="https://alliance360.southeastpropane.org/embed.js"></script>

Set data-sticky="0" on that div to keep the map in place.

== Updating the embed ==

Third-party sites load /embed.js and cannot add a cache-busting query
string, so that file must not use a year-long Cache-Control. WordPress
serves it with a one-hour TTL (and stale-while-revalidate of a day) so
hosts pick up loader changes without recopying the snippet. After a
release, purge Cloudflare for /embed.js so the edge does not keep an
older copy.

nginx on this host answers missing .js files with 404 and never asks
WordPress. Do not rewrite /embed.js to
wp-content/plugins/low-dealer-locator/assets/embed.js: that static file
is cached for ten years. Use a Cloudflare URL Rewrite that sends the
pretty address to PHP:

    If URI Path equals /embed.js
    Then Rewrite to /index.php?low_dl_embed_js=1

Then purge /embed.js. After that, WordPress serves the loader with a
one-hour cache. If nginx can be edited instead:

    location = /embed.js {
        rewrite ^ /index.php last;
    }

== Caching the REST API ==

GET /wp-json/low-dealer-locator/v1/dealers and /v1/search are public and
cacheable. They send Access-Control-Allow-Origin: * and Vary:
Accept-Encoding so one cached copy works for every embed host. They do
not include cookies, nonces, or per-user fields.

On Cloudflare, add a Cache Rule so those URLs are eligible and origin
headers are respected:

    If URI Path starts with /wp-json/low-dealer-locator/
    Then Eligible for cache
    Origin Cache Control: On
    Browser TTL: Respect origin

Without that rule, Cloudflare often skips JSON. After a dealer import
or Clear dealer cache, purge that path prefix if the edge still shows
old results past s-maxage.

== Changelog ==

= 0.3.27 =
* Plugin updates no longer rebuild WordPress permalinks on every version bump, which could stall the site for a minute.

= 0.3.26 =
* The sticky map leaves a 20px gap at the top of the viewport while it follows a long results list.

= 0.3.25 =
* Flush embed.js rewrite rules on init so a version bump does not take the site down. Document the Cloudflare rewrite from /embed.js to /index.php?low_dl_embed_js=1.

= 0.3.24 =
* Dealers and search REST responses are cached. Search no longer sends no-store. Clear dealer cache on the General tab bumps the data version. Document the Cloudflare cache rule for /wp-json/low-dealer-locator/*.

= 0.3.23 =
* WordPress serves /embed.js with a one-hour cache and an ETag. Locator, Leaflet, and locator stylesheet URLs use the file’s modified time so browsers fetch a changed file. After a release, purge Cloudflare for /embed.js.

= 0.3.22 =
* The shortcode locator grows with a long results list and keeps the map in view while the page scrolls, matching the embed. Use sticky_offset for a fixed header, or sticky="0" to turn that off.

= 0.3.21 =
* The embedded map stays in view while the host page scrolls a long results list. Add data-sticky-offset for a fixed header, or data-sticky="0" to turn that off.

= 0.3.20 =
* The embed locator lets the results list grow the frame. The shortcode still scrolls a capped list. The embed map stays in view in the two-column layout.

= 0.3.19 =
* Copy coordinates from Physical Location reads the same latitude and longitude Toolset shows in the editor.

= 0.3.18 =
* The public dealers JSON includes only dealers with map coordinates. The Geocoding tab lists published dealers that are missing latitude and longitude, and shows the geocoding queue size, next run, and last run.

= 0.3.17 =
* The Embed tab copies a two-line snippet that loads /embed.js. That file is the same static loader as before.

= 0.3.16 =
* The Embed tab copies a two-line snippet. A static embed.js on this site adds the locator iframe. The frame starts at a height based on the page width, then matches the locator after it loads.

= 0.3.15 =
* The Embed tab copies a script from this site that adds the locator iframe. The frame starts at a height based on the page width, then matches the locator after it loads. An inline copy is included for sites that cannot load that script.

= 0.3.14 =
* The Dealer Service Area form opens only when its button is clicked, and it stays closed after a save.
* The form can set latitude and longitude. A saved pair is kept instead of being replaced by an address lookup. Find coordinates links to the free OpenStreetMap search.
* The General tab chooses which roles can see and save that form.
* The Geocoding tab can copy coordinates already stored for Physical Location into empty latitude and longitude fields. A street address with no coordinates is skipped.
* The Embed tab provides iframe code. The public embed page shows only the locator.
* The locator shows a short starting hint and a spinner while a search or Use my location is working.
* low_dl_query_args, low_dl_cache_key, and low_dl_dealers can change which dealers are returned. Saving, trashing, or deleting a dealer bumps the dealer-list cache version.

= 0.3.13 =
* Use my location matches a listed zip, a checked state, or a radius from the visitor's exact location. Uncheck Match zip codes and states on the Locator tab to match only a radius, then the closest dealers.
* Use my location puts that zip in the search field, or the coordinates when the lookup does not succeed.
* Changing Show updates the current search. A repeated search uses a saved geocoder result and does not send another geocoder request.
* Another plugin can show [low_dealer_service_area id="123"]. do_shortcode() works after this plugin has loaded.

= 0.3.12 =
* [low_dealer_service_area] on a dealer shows a Dealer Service Area button to people who can edit that dealer.
* The button opens the radius, states, and zip codes for that dealer.

= 0.3.11 =
* Field Mapping can read a one-line full address, such as 7617 Duncan Bridge Rd. Cleveland, GA 30528.
* That address can replace Street, City, State, and ZIP for the map, the popup, and coordinate lookup.

= 0.3.10 =
* Dealer names show characters such as & instead of HTML codes like &#038;.
* The locator has a Show menu for 5, 10, 25, or 50 nearest dealers.

= 0.3.9 =
* Hovering or clicking the searched marker shows the zip, address, or coordinates that were searched.

= 0.3.8 =
* An uploaded dealer marker has a size, from 16 to 128 pixels on the longest side.
* Hovering a dealer pin shows the dealer name.

= 0.3.7 =
* Dealer pins can be a colored circle, the standard map pin, or one uploaded image.
* OpenStreetMap does not publish other marker icons.

= 0.3.6 =
* The public dealer list includes only dealers that have a service location.
* The Locator tab has a searched marker color, separate from the dealer pin color.
* Hover or click the searched marker to see Searched location.

= 0.3.5 =
* A zip search shows a pin for each matching dealer, along with the searched zip.
* Use my location sits to the left of the search field.
* Documentation includes this site's dealer JSON address.

= 0.3.4 =
* Clicking a dealer pin opens a popup with that dealer's details.

= 0.3.3 =
* A dealer service area can be a radius, US states, zip codes, or any combination.
* The Instructions tab explains how those three choices match a search.

= 0.3.2 =
* Settings includes an Instructions tab with the full usage guide.
* The missing-coordinates notice can be closed, and only Administrators see it.

= 0.3.1 =
* Readme explains how Check for updates installs a newer GitHub release.

= 0.3.0 =
* Initial release.
* Updates install from GitHub releases. The Plugins screen includes Check for
  updates.
