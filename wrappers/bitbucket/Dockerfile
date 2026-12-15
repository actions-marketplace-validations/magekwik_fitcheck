# MageKwik FitCheck pipe image: the main image plus the pipe entrypoint.
# The base is pinned to an exact release (Atlassian's pipe checklist asks for pinned base images);
# the release build passes the matching version.
ARG FITCHECK_IMAGE=ghcr.io/magekwik/fitcheck:1.3.0
FROM ${FITCHECK_IMAGE}

COPY pipe.sh /pipe.sh
COPY pipe.yml README.md LICENSE.txt /
RUN chmod +x /pipe.sh

ENTRYPOINT ["/pipe.sh"]
