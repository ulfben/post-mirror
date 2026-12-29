# Setting up Make

[Make](https://www.make.com/) reads your posts from LinkedIn and sends them to
Post Mirror on your WordPress site. You need:

- a Make account; the free plan is enough to start
- a LinkedIn account that is an admin of the organisation's page
- a WordPress site with Post Mirror installed and active, its public address,
  and a Make token created under **Settings > Post Mirror**

There are three scenarios, each a file in [`make/`](../make):

| Scenario | File | What it does | When to run it |
|---|---|---|---|
| Acquisition | `acquisition.blueprint.json` | Sends new posts to Post Mirror | Every night |
| Recovery | `recovery.blueprint.json` | Gets new download addresses for images that are still missing | Every night, an hour later |
| Fetch | `fetch.blueprint.json` | Gets posts you have [asked for](../README.md#get-one-post-again) | By hand |

Post Mirror does the work inside WordPress, so there is no separate server to
install or keep running. The settings page shows the exact **Prepare**,
**Images** and **Status** addresses to use.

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
   settings page shows the full addresses.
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

## 3. Create the other two scenarios

Import `recovery.blueprint.json` and `fetch.blueprint.json` in the same way. In
each, choose your LinkedIn connection in the LinkedIn modules, and your site
address and Post Mirror connection in the HTTP modules.

Run each one once. With nothing to do, they stop after the first module.

Recovery is needed because LinkedIn's image download addresses expire. The
acquisition scenario can only download an image while its address is fresh;
recovery asks Post Mirror which images are still missing and gets new addresses
for them.

## 4. Turn on the schedule

1. Set **Limit** in the acquisition scenario back to `20`.
2. Schedule it to run every night, and the recovery scenario an hour later.
3. Leave the fetch scenario switched off. **Run once** works anyway.

Each run continues where the last one stopped, so older posts arrive 20 at a
time until Post Mirror has caught up. After a few nights, check how many
credits a run costs: it depends on the number of images.

## Keep post content out of Make's history

Make saves what each run handled, including post text and image addresses. When
everything works, turn on **Confidential data** in each scenario's settings. It
also hides that data from you, so do it after testing.
