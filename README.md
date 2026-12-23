# Post Mirror: proof of concept

A WordPress plugin that takes the same requests from Make as
linkedin-wordpress-mirror's receiver and imports the posts by itself, with no
other server. "Post Mirror" is a working name.

- `plugin/post-mirror/`: the plugin, one file.
- `lab/`: a private WordPress with shared-host limits (128 MB, 30 s, no shell
  functions). `bash lab/setup.sh` starts it; secrets go to `lab/.env`.
- `tests/poc_test.py`: `python3 tests/poc_test.py contract parity expired bulk
  killed noloopback`, on the machine that runs the lab. `parity` needs
  linkedin-wordpress-mirror's `linkedin_mirror` folder in `reference/`.

Not in it: settings and status pages, YouTube embeds, link expansion and page
titles, the report of rejected posts, `fetch`, `reconcile`, reshares, recognising
imports that carry only the attribution link, and moving a queue from the Python version.
