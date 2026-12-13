=== RaffleQR History ===
Requires at least: 5.3
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPL-2.0-or-later

Saves past RaffleQR drawings to this site's database, so signed-in staff see the same history in every browser.

== What it does ==

RaffleQR is a single HTML page for running QR-code raffles. On its own it keeps past
drawings in the browser, so a different laptop, a different browser, or a cleared
browser starts with an empty list.

With this plugin active, the RaffleQR page checks whether the person running it is
signed in to WordPress. If they are, and their account can edit pages (Editors and
Administrators), every drawing is saved to a table in this site's database
(wp_raffleqr_drawings, with your table prefix). Anyone else signed in with the same
access sees the same list.

On a site running this plugin:

* Only signed-in staff can run a drawing. Anyone else who opens the page gets a sign-in
  screen instead of the host board.
* Each drawing's public key is recorded when staff start it. Phones check that record,
  so a QR code someone made with their own copy of the page, pointing at this site's
  address, is blocked with "This QR code isn't from this website".
* The "Past raffles" list exists only for signed-in staff. Nobody else sees it or any hint
  of it, and the page keeps no history in their browser. Signing out removes the site's
  list from that browser.

Phones only ask the plugin one question, whether a drawing is genuine. Everything else goes
between the host laptop and the plugin.

== Setup ==

1. In WordPress go to Plugins > Add New > Upload Plugin, choose raffleqr-history.zip,
   then Install and Activate.
2. Put the RaffleQR index.html on the same website as WordPress, for example in a
   folder so it opens at https://your-site.org/win/.
3. Sign in to WordPress, then open the RaffleQR page. Under "Past raffles" it should say
   "Saved to this website's database."

If WordPress is installed in a subfolder (https://your-site.org/blog/), add this line
inside the <head> of the RaffleQR page:

    <meta name="raffleqr-wordpress" content="https://your-site.org/blog">

The page and WordPress must be on the same domain. Sign-in does not carry across domains.

To call it something other than a raffle on every laptop without changing a setting on
each one, add this to the page's <head> as well:

    <meta name="raffleqr-term" content="opportunity drawing">

A host can still change the word under Event settings on their own laptop.

== Who can use it ==

Editors and Administrators by default. To change that, add to a small custom plugin or
your theme's functions.php:

    add_filter( 'raffleqr_capability', function () { return 'manage_options'; } );

== Data ==

Each drawing stores the event name, start time, entrant names, and the winners with
their prizes. Deleting the plugin leaves the table and its data in place. To remove the
data, drop the wp_raffleqr_drawings table.

== API ==

All routes are under /wp-json/raffleqr/v1/ and need a signed-in user with the capability
above, except /status.

GET    /status            Is the plugin here, is the user signed in, can they manage drawings
GET    /drawings          Newest 300 drawings
PUT    /drawings/{id}     Save a drawing (an older copy never overwrites a newer one)
DELETE /drawings/{id}     Delete a drawing
POST   /events/{topic}    Record a drawing's public key when staff start it
GET    /events/{topic}?key=...   Public: {"valid": true|false}, nothing else

POST with an X-HTTP-Method-Override header also works, for hosts that block PUT and DELETE.
