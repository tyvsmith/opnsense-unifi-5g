PLUGIN_NAME=	u5g-wan
PLUGIN_VERSION=	0.5.1
PLUGIN_COMMENT=	UniFi 5G Max WAN
PLUGIN_WWW=	https://github.com/tyvsmith/opensense-unifi-5g-max
PLUGIN_LICENSE=	APACHE20
PLUGIN_DEPENDS=	opnsense

PLUGINSDIR?=	${.CURDIR}/../..
.if exists(${PLUGINSDIR}/Mk/plugins.mk)
.include "${PLUGINSDIR}/Mk/plugins.mk"
.else
package:
	./build.sh
.endif
