# Setting up Make

[Make](https://www.make.com/) reads your posts from LinkedIn and sends them to
Post Mirror on your WordPress site. You need:

- a Make account; the free plan is enough
- a LinkedIn account that is an admin of the organisation's page
- a WordPress site with Post Mirror installed and active, its public address,
  and a Make token created under **Settings > Post Mirror**

There are two scenarios, each a file in [`make/`](../make):

| Scenario | File | What it does | When to run it |
|---|---|---|---|
| Acquisition | `acquisition.blueprint.json` | Sends new posts to Post Mirror | Every night |
| Recovery | `recovery.blueprint.json` | Collects requested and temporarily failed posts, then gets new download addresses for missing images | Every night, an hour later |

Post Mirror does the work inside WordPress, so there is no separate server to
install or keep running. The **Settings** tab under **Settings > Post Mirror**
shows the exact **Prepare**, **Images** and **Status** addresses to use.

## 1. Create the acquisition scenario

1. Create a scenario in Make. Open the `…` menu at the bottom, choose **Import
   Blueprint** and pick `acquisition.blueprint.json`.
2. Open **Watch organization posts**. Add a connection with your LinkedIn
   account, choose your organisation under **Company**, and set **Limit** to
   `5` for the first test.
3. Choose the same connection in **Get full posts** and **Get image download
   URLs**.
4. In **Queue posts and find missing images** and **Supply image download
   URLs**, replace `https://example.invalid/wp-json/post-mirror/v1` with your
   site's address. Keep the end of it, `/prepare` or `/images`. The Post Mirror
   **Settings** tab under **Settings > Post Mirror** shows the full addresses.
5. In the first of those two, add a connection for Post Mirror. Then choose it
   in the second one too.
   - **API key:** `Bearer`, a space, and the Make token from **Settings >
     Post Mirror**
   - **API key placement:** in the header
   - **API key parameter name:** `Authorization`
   - **Restrict requests to service URLs:** yes
   - **Allowed service origins:** your site's address without a path, such as
     `https://example.org`
6. Right-click **Watch organization posts**, select **Choose where to start**,
   and pick **All** to import the page's whole history, oldest posts first. Pick
   **From now on** to import only new posts.
7. Save.

Keep the token in the connection only. Anyone who can open or export the
scenario can read what is written in its modules.

## 2. Test it

1. Click **Run once**.
2. Open the output of **Queue posts and find missing images**. `accepted` is
   the number of posts queued. `skipped` counts posts that aren't imported,
   mostly [short reshares](../README.md#reshares-and-skipped-posts). If all five were skipped, run it
   again to get the next five.
3. Wait a minute or two, then look under **Posts → Pending** in WordPress.
   Compare a few posts with LinkedIn: title, date, text, links and images.

If something is missing, open **Settings > Post Mirror** and **Tools > Site
Health** to see what Post Mirror says.

## 3. Create the recovery scenario

Import `recovery.blueprint.json` in the same way. Choose your LinkedIn
connection in **Get requested posts** and **Get image download URLs**, and your
site address and Post Mirror connection in the four HTTP modules:
**Find requested posts and missing image downloads**, **Queue requested posts**,
**Find missing image downloads** and **Supply image download URLs**.

Run it once. With nothing to do, it stops after the first module and uses one
Make operation.

Recovery is needed because LinkedIn's image download addresses expire. The
acquisition scenario can only download an image while its address is fresh.
Recovery also collects two kinds of posts:

- posts a person has [asked for](../README.md#get-one-post-again) in wp-admin
- posts whose Prepare answer from LinkedIn was 429 or a 5xx error

A requested post arrives with the next recovery run, or at once if you press
**Run once** in Make. The router runs its post route first and its image route
second, so images for the posts just fetched are collected in the same run. An
error in one batch of posts is ignored so the image route still runs.

## 4. Turn on the schedule

1. Set **Limit** in the acquisition scenario back to `20`.
2. Schedule it to run every night, and the recovery scenario an hour later.

Each acquisition run continues where the last one stopped, so older posts
arrive 20 at a time until Post Mirror has caught up. After a few nights, check
how many credits a run costs: it depends on the number of requested posts and
images.

## Keep post content out of Make's history

Make saves what each run handled, including post text and image addresses. When
everything works, turn on **Confidential data** in each scenario's settings. It
also hides that data from you, so do it after testing.

## LinkedIn API version

LinkedIn's versioned Marketing API releases a new version each month and
supports each version for at least one year before it retires it. Every
versioned request must send a `Linkedin-Version` header in `YYYYMM` form; a
missing or retired version returns an error. See LinkedIn's
[versioning documentation](https://learn.microsoft.com/en-us/linkedin/marketing/versioning)
for the supported versions.

The version is in the `Linkedin-Version` request header of each LinkedIn
module: **Get full posts** and **Get image download URLs** in acquisition, and
**Get requested posts** and **Get image download URLs** in recovery. The
blueprints in this repository and `API_VERSION` in
[`make/build_blueprints.py`](../make/build_blueprints.py) use `202611`.

To change the version in a scenario that is already installed, open each
LinkedIn module, find the `Linkedin-Version` header and replace its value with
a currently supported version. You can also import the updated blueprint
again and reconnect your LinkedIn account and Post Mirror connection.

## Make operations

Make counts a run of a module as one operation and splitting an array in an
iterator as one; routers, filters and error handlers cost none. A recovery
night with nothing to do stops at both route filters and costs 1 operation, for
its first Prepare module. One requested post with two images, fetched and
recovered in the same run, costs 11 operations: the first Prepare (1), the
post route's iterator and its four modules (5), and the image route's second
Prepare, its iterator over the single two-image batch and its three modules
(5). Each further batch of up to 20 posts or images adds four or three
operations, respectively.
