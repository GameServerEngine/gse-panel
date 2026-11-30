# Apache vhost for the PUBLIC READ address of ntfy. Example only: install-ntfy.sh fills in the two
# placeholders and writes it next to your other sites; it does not enable it.
# Needs: a2enmod ssl proxy proxy_http proxy_wstunnel rewrite headers
#
# What it allows from outside: GET, HEAD and OPTIONS (reading and subscribing: JSON/SSE/raw streams,
# websocket, the web app). What it refuses: PUT, POST and DELETE, and the GET forms that publish
# (/<topic>/publish, /send and /trigger). Creating notifications happens only through the panel,
# which talks to ntfy on @@LISTEN@@ directly. ntfy itself also refuses writes without the publish token.

<VirtualHost *:443>
	ServerName @@PUBLIC_HOST@@

	SSLEngine on
	# Put your certificate paths here (for example the ones certbot made):
	SSLCertificateFile /etc/letsencrypt/live/@@PUBLIC_HOST@@/fullchain.pem
	SSLCertificateKeyFile /etc/letsencrypt/live/@@PUBLIC_HOST@@/privkey.pem

	# Websocket subscriptions (the web app and the phone app use them when they can).
	RewriteEngine on
	RewriteCond %{HTTP:Upgrade} =websocket [NC]
	RewriteRule ^/(.*)$ ws://@@LISTEN@@/$1 [P,L]

	# Everything else, including SSE streams, goes to ntfy. Streams stay open, so the timeout is long.
	ProxyPreserveHost on
	ProxyTimeout 3700
	ProxyPass / http://@@LISTEN@@/
	ProxyPassReverse / http://@@LISTEN@@/

	# Reading only.
	<Location />
		<RequireAll>
			Require all granted
			Require method GET HEAD OPTIONS
		</RequireAll>
	</Location>

	# GET can publish in ntfy, so those paths are refused too.
	<LocationMatch "/(publish|send|trigger)/?$">
		Require all denied
	</LocationMatch>
</VirtualHost>
