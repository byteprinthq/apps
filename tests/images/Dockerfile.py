FROM byteprint-game:1
COPY --chmod=755 entrypoint.sh /entrypoint.sh
USER container
CMD ["/entrypoint.sh"]
