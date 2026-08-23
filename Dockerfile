# Container image for the gateway cloud bootstrap.
#
# The build context is the REPOSITORY ROOT, not cloud/. The cloud build is a
# Gradle composite that consumes ../android-gateway/gateway-core, so a context
# rooted at cloud/ cannot see the module it depends on and the build fails.
#
# Two stages so the runtime image carries a JRE and the application, not a JDK
# and a Gradle cache.

FROM eclipse-temurin:17-jdk AS build
WORKDIR /src

# gateway-core first: it changes far less often than the cloud module, so this
# layer stays cached across most rebuilds.
COPY android-gateway/ android-gateway/
COPY cloud/ cloud/

WORKDIR /src/cloud
RUN chmod +x gradlew && ./gradlew --no-daemon installDist

FROM eclipse-temurin:17-jre
WORKDIR /app

# Not root. The process needs no privilege beyond binding an unprivileged port.
RUN useradd --system --uid 10001 --home /app gateway
COPY --from=build /src/cloud/build/install/rts-cloud-bootstrap/ /app/
USER 10001

# Cloud Run assigns PORT and the process must honour it; this is only a default
# for other runtimes. The bind address resolves to 0.0.0.0 inside a managed
# container - see HttpApi.resolveBindAddress.
ENV PORT=8080
EXPOSE 8080

# No arguments: the default action is to serve. Cloud Run must never need
# interactive input to start.
ENTRYPOINT ["/app/bin/rts-cloud-bootstrap"]
